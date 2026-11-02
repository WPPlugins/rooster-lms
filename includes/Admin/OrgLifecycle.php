<?php

namespace RoosterLMS\Admin;

use RoosterLMS\Data\DbError;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Names;
use RoosterLMS\Orgs\OrgDeletion;
use RoosterLMS\Orgs\OrgStatus;

defined( 'ABSPATH' ) || exit;

final class OrgLifecycle {

	public const ARCHIVE = 'rooster_lms_org_archive';

	public const RESTORE = 'rooster_lms_org_restore';

	public const DELETE = 'rooster_lms_org_delete';

	public const BULK = 'rooster_lms_orgs_bulk';

	public const ACTIONS = array(
		self::ARCHIVE => 'archive',
		self::RESTORE => 'restore',
		self::DELETE  => 'delete',
		self::BULK    => 'bulk',
	);

	private const REASONS = array(
		'not_archived'           => 'org_not_archived',
		OrgDeletion::IN_PROGRESS => 'org_deletion_in_progress',
		'blocked'                => 'org_delete_blocked',
		'orgs'                   => 'org_delete_too_many',
	);

	public function archive(): void {
		$id     = AdminPost::verify( self::ARCHIVE, AdminModule::ORGS_CAP );
		$result = AdminPost::attempt(
			static function () use ( $id ): string {
				Services::orgs()->archive( $id, AdminPost::actor() );
				return 'object_archived';
			},
			self::REASONS
		);
		AdminPost::redirect( AdminPost::back( OrgsPage::list_url() ), $result[0], $result[1] );
	}

	public function restore(): void {
		$id     = AdminPost::verify( self::RESTORE, AdminModule::ORGS_CAP );
		$result = AdminPost::attempt(
			static function () use ( $id ): string {
				Services::orgs()->restore( $id, AdminPost::actor() );
				return 'object_restored';
			},
			self::REASONS
		);
		AdminPost::redirect( AdminPost::back( OrgsPage::list_url() ), $result[0], $result[1] );
	}

	public function delete(): void {
		AdminPost::verify( self::DELETE, AdminModule::ORGS_CAP );
		$ids = Request::posted_ints( 'orgs' );
		try {
			$runs = ( new OrgDeletion() )->start( $ids, Request::posted_flag( 'delete_accounts' ), AdminPost::actor() );
		} catch ( DomainError $e ) {
			AdminPost::redirect( OrgsPage::delete_url( $ids ), AdminPost::error_key( $e, self::REASONS ) );
			return;
		} catch ( DbError $e ) {
			AdminPost::redirect( OrgsPage::delete_url( $ids ), ErrorCode::DB->value );
			return;
		}
		AdminPost::redirect( OrgsPage::list_url( 'archived' ), 'org_delete_started', array( count( $runs ), 1 === count( $runs ) ? (int) ( $runs[0]->options['org'] ?? 0 ) : 0 ) );
	}

	public function bulk(): void {
		$request = Bulk::read( self::BULK, AdminModule::ORGS_CAP );
		$back    = AdminPost::back( OrgsPage::list_url() );
		$ids     = $request['ids'];
		if ( array() === $ids ) {
			AdminPost::redirect( $back, 'nothing_changed' );
			return;
		}
		if ( Bulk::DELETE === $request['op'] ) {
			if ( count( $ids ) > OrgDeletion::MAX ) {
				AdminPost::redirect( $back, 'org_delete_too_many' );
				return;
			}
			wp_safe_redirect( \RoosterLMS\Admin\View::sign( OrgsPage::delete_url( $ids ) ) );
			exit;
		}
		$actor   = AdminPost::actor();
		$service = Services::orgs();
		$call    = match ( $request['op'] ) {
			Bulk::ARCHIVE => static fn( int $id ) => $service->archive( $id, $actor ),
			Bulk::RESTORE => static fn( int $id ) => $service->restore( $id, $actor ),
			default => null,
		};
		if ( null === $call ) {
			AdminPost::redirect( $back, 'nothing_changed' );
			return;
		}
		$names   = Services::org_repo()->names( $ids, Names::display_language() );
		$outcome = new BulkOutcome( self::BULK );
		$partly = Bulk::RESTORE === $request['op'] ? array_flip( OrgDeletion::partly_deleted_ids( $ids ) ) : array();
		foreach ( $ids as $id ) {
			$name = (string) ( $names[ $id ] ?? '#' . $id );
			$status = Bulk::ARCHIVE === $request['op'] || Bulk::RESTORE === $request['op'] ? Services::org_repo()->get( $id )?->status : null;
			if ( Bulk::ARCHIVE === $request['op'] && OrgStatus::ARCHIVED === $status ) {
				$outcome->failed( $id, $name, __( 'It is archived already.', 'rooster-lms' ) );
				continue;
			}
			if ( Bulk::RESTORE === $request['op'] && null !== $status && OrgStatus::ARCHIVED !== $status ) {
				$outcome->failed( $id, $name, __( 'It is not archived.', 'rooster-lms' ) );
				continue;
			}
			if ( isset( $partly[ $id ] ) ) {
				$outcome->failed( $id, $name, __( 'Partly deleted — restore it from its own row, which lists what was removed.', 'rooster-lms' ) );
				continue;
			}
			$outcome->apply( $id, $call, $name );
		}
		$outcome->redirect( $back, Bulk::ARCHIVE === $request['op'] ? 'archived' : 'restored', '' );
	}
}

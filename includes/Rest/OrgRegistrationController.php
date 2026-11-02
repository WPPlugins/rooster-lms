<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Orgs\Org;
use RoosterLMS\Orgs\OrgSettings;
use RoosterLMS\Orgs\Registration\FieldSet;
use RoosterLMS\Orgs\Registration\FieldStore;
use RoosterLMS\Orgs\Templates;

defined( 'ABSPATH' ) || exit;

final class OrgRegistrationController extends Controller {

	public const ROUTES = array(
		'/orgs/(?P<org>\d+)/registration/sync'   => array( 'POST' ),
		'/orgs/(?P<org>\d+)/registration/fields' => array( 'GET' ),
	);

	public function register_routes(): void {
		$org = Args::id( __( 'Organisation ID.', 'rooster-lms' ) );
		$this->route(
			'/orgs/(?P<org>\d+)/registration/sync',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'sync' ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => array(
						'org'     => $org,
						'preview' => Args::boolean( __( 'Only show what would be added, refreshed, skipped or adjusted (false: apply it).', 'rooster-lms' ), true ),
						'lang'    => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/orgs/(?P<org>\d+)/registration/fields',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'fields' ),
					'permission_callback' => array( $this, 'can_manage_members' ),
					'args'                => array(
						'org'  => $org,
						'lang' => Args::lang(),
					),
				),
			)
		);
	}

	public function can_manage( \WP_REST_Request $request ) {
		return $this->can( 'rooster_lms_manage_org', self::int( $request, 'org' ) );
	}

	public function can_manage_members( \WP_REST_Request $request ) {
		return ( new StaffController() )->can_manage_members( $request );
	}

	public function sync( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ): \WP_REST_Response {
				$org_id = self::int( $request, 'org' );
				$org    = self::org( $org_id );
				if ( (bool) $request->get_param( 'preview' ) ) {
					return self::no_store( self::outcome( Templates::sync_fields( $org, $org->settings, $lang ) ) );
				}
				if ( ! OrgSettings::regf_ready() ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'schema' ) );
				}
				$actor  = self::org_actor();
				$result = Transaction::run(
					static function () use ( $org, $org_id, $lang, $actor ): array {
						$held = Services::orgs()->for_update( $org_id );
						$out  = Templates::sync_fields( $org, $held->settings, $lang );
						if ( $out['set'] instanceof FieldSet ) {
							Services::orgs()->update_settings( $org_id, array( 'registration' => $out['set']->to_array() ), $actor );
						}
						return $out;
					}
				);
				$fresh = self::org( $org_id );
				if ( $result['set'] instanceof FieldSet ) {
					Templates::import_field_texts( $fresh, $result['before'], $result['fields'] );
				}
				return self::no_store( self::outcome( $result ) + array( 'registration' => FieldStore::view( $fresh, $lang, FieldSet::hidden_root( $org_id ), true ) ) );
			}
		);
	}

	public function fields( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ): \WP_REST_Response {
				$org_id = self::int( $request, 'org' );
				$org    = Services::org_repo()->get( $org_id );
				if ( null === $org ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				$view = FieldStore::view( $org, $lang, FieldSet::hidden_root( $org_id ), false );
				if ( in_array( 'job_role', array_column( $view['fields'], 'core' ), true ) ) {
					$roles = self::job_roles( $org_id, $lang );
					if ( array() !== $roles ) {
						$view['job_roles'] = $roles;
					}
				}
				return self::no_store( $view );
			}
		);
	}

	private static function job_roles( int $org_id, string $lang ): array {
		$names = array();
		foreach ( Services::job_role_repo()->for_org( $org_id ) as $role ) {
			$names[ $role->id ] = (string) $role->name;
		}
		if ( array() === $names ) {
			return array();
		}
		$shown = '' === $lang || Names::match( $lang ) === Names::match( Names::default_language() ) ? array() : Services::strings()->translate_many( TextObject::JOB_ROLE, $names, $lang );
		$out   = array();
		foreach ( $names as $id => $name ) {
			$text  = (string) ( $shown[ $id ] ?? '' );
			$out[] = array(
				'id'   => (int) $id,
				'name' => '' !== $text ? $text : $name,
			);
		}
		return $out;
	}

	private static function outcome( array $result ): array {
		$row = static fn( array $r ): array => array(
			'reason' => (string) ( $r['reason'] ?? '' ),
			'key'    => (string) ( $r['key'] ?? '' ),
		);
		return array(
			'added'     => array_values( $result['added'] ),
			'refreshed' => array_values( $result['refreshed'] ),
			'skipped'   => array_map( $row, $result['skipped'] ),
			'adjusted'  => array_map( $row, $result['adjusted'] ),
		);
	}

	private static function org( int $org_id ): Org {
		Services::org_repo()->forget( $org_id );
		$org = Services::org_repo()->get( $org_id );
		if ( null === $org ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		return $org;
	}
}

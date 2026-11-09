<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Core\Clock;
use RoosterLMS\Domain\Services;
use RoosterLMS\Orgs\OrgScope;
use RoosterLMS\Reports\Export\ExportFormat;
use RoosterLMS\Reports\Export\ExportToken;
use RoosterLMS\Reports\Export\MembersExport;

defined( 'ABSPATH' ) || exit;

class ExportsController extends Controller {

	public const MEMBERS = 'members';

	public function register_routes(): void {
		$this->route(
			'/orgs/(?P<org>\d+)/exports',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create' ),
					'permission_callback' => array( $this, 'can_view' ),
					'args'                => array(
						'org'       => Args::id( __( 'Organisation ID.', 'rooster-lms' ) ),
						'kind'      => Args::choice( array( 'progress', self::MEMBERS ), 'progress', __( 'What to export: the progress report, or the members as a staff sheet that imports back.', 'rooster-lms' ) ),
						'format'    => Args::choice( array_map( static fn( ExportFormat $f ): string => $f->value, ExportFormat::cases() ), ExportFormat::XLSX->value, __( 'File format.', 'rooster-lms' ) ),
						'course_id' => Args::optional_id( __( 'Only this course (0 = all).', 'rooster-lms' ) ),
						'status'    => Args::choice( OrgReportsController::STATUS_VIEWS, 'all', __( 'Progress status filter.', 'rooster-lms' ) ),
						'search'    => Args::search(),
						'orderby'   => Args::choice( Args::REPORT_ORDERBY, 'name', __( 'Sort key.', 'rooster-lms' ) ),
						'order'     => Args::choice( array( 'asc', 'desc' ), 'asc', __( 'Sort direction.', 'rooster-lms' ) ),
						'lang'      => Args::lang(),
					) + Args::member_filters(),
				),
			)
		);
		$this->route(
			'/exports/(?P<token>[A-Za-z0-9_.-]+)',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'download' ),
					'permission_callback' => array( $this, 'can_download' ),
					'args'                => array(
						'token' => Args::schema(
							array(
								'description' => __( 'Export token from the export request.', 'rooster-lms' ),
								'type'        => 'string',
								'maxLength'   => 4096,
								'pattern'     => '^[A-Za-z0-9_.-]+$',
								'required'    => true,
							)
						),
						'lang'  => Args::lang(),
					),
				),
			)
		);
	}

	public function can_view( \WP_REST_Request $request ) {
		$allowed = $this->can( 'rooster_lms_view_org_reports', self::int( $request, 'org' ) );
		if ( true === $allowed && self::MEMBERS === $request->get_param( 'kind' ) ) {
			return $this->can( 'rooster_lms_manage_org_members', self::int( $request, 'org' ) );
		}
		return $allowed;
	}

	public function can_download( \WP_REST_Request $request ) {
		$user = self::user();
		if ( $user <= 0 ) {
			return Errors::not_logged_in();
		}
		$report = ExportToken::verify_report( self::str( $request, 'token' ), $user );
		if ( null !== $report && self::MEMBERS === $report['kind'] ) {
			$scope = OrgScope::for_user( $user );
			$org   = (int) ( $report['query']['org'] ?? 0 );
			return $org > 0 && $scope->can_view_reports( $org ) && $scope->can_manage_members( $org ) ? true : Errors::forbidden();
		}
		if ( null !== $report ) {
			return ReportExportsController::allowed( $report['kind'], $report['query'], $user ) ? true : Errors::forbidden();
		}
		$verified = ExportToken::verify( self::str( $request, 'token' ), $user );
		if ( null === $verified || ! OrgScope::for_user( $user )->can_view_reports( $verified['query']->org_id ) ) {
			return Errors::forbidden();
		}
		return true;
	}

	public function create( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ): \WP_REST_Response|\WP_Error {
				$format = ExportFormat::from( self::str( $request, 'format' ) );
				if ( self::MEMBERS === self::str( $request, 'kind' ) ) {
					$token = ExportToken::issue_report(
						self::user(),
						self::MEMBERS,
						array(
							'org'  => self::int( $request, 'org' ),
							'lang' => $lang,
						),
						$format
					);
				} else {
					$query = OrgReportsController::query( $request, $lang );
					if ( $query->not_assigned && array() === $query->course_list() ) {
						return new \WP_Error( 'rest_invalid_param', __( 'Choose a course to see the learners it is not assigned to.', 'rooster-lms' ), array( 'status' => 400 ) );
					}
					$token = ExportToken::issue( self::user(), $query, $format );
				}
				return new \WP_REST_Response(
					array(
						'url'        => DownloadRoute::url( 'export', '/exports/' . $token ),
						'expires_at' => gmdate( 'Y-m-d H:i:s', Clock::timestamp() + ExportToken::TTL ),
						'format'     => $format->value,
					),
					200
				);
			}
		);
	}

	public function download( \WP_REST_Request $request ) {
		$user   = self::user();
		$report = ExportToken::verify_report( self::str( $request, 'token' ), $user );
		if ( null !== $report && self::MEMBERS === $report['kind'] ) {
			$lang = (string) ( $report['query']['lang'] ?? '' );
			$org  = (int) ( $report['query']['org'] ?? 0 );
			return $this->run(
				$request,
				function () use ( $user, $org, $lang, $report ) {
					$scope = OrgScope::for_user( $user );
					$scope->require_members( $org );
					return $this->deliver(
						static function ( $out ) use ( $scope, $org, $lang, $report ): void {
							( new MembersExport() )->stream( $scope, $org, $lang, $report['format'], $out );
						}
					);
				}
			);
		}
		if ( null !== $report ) {
			$lang = (string) ( $report['query']['lang'] ?? '' );
			if ( '' === self::str( $request, 'lang' ) && '' !== $lang && in_array( $lang, Args::languages(), true ) ) {
				$request->set_param( 'lang', $lang );
			}
			return $this->run(
				$request,
				fn() => $this->deliver(
					static function ( $out ) use ( $report, $user ): void {
						ReportExportsController::stream( $report, $user, $out );
					}
				)
			);
		}
		$verified = ExportToken::verify( self::str( $request, 'token' ), $user );
		if ( null === $verified ) {
			return Errors::forbidden();
		}
		if ( '' === self::str( $request, 'lang' ) && '' !== $verified['query']->lang && in_array( $verified['query']->lang, Args::languages(), true ) ) {
			$request->set_param( 'lang', $verified['query']->lang );
		}
		return $this->run(
			$request,
			function () use ( $user, $verified ) {
				$scope = OrgScope::for_user( $user );
				$scope->require_reports( $verified['query']->org_id );
				return $this->deliver(
					static function ( $out ) use ( $scope, $verified ): void {
						Services::report_export()->stream( $scope, $verified['query'], $verified['format'], $out );
					}
				);
			}
		);
	}
}

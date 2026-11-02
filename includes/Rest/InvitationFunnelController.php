<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Domain\Actor;
use RoosterLMS\Invitations\InvitationKind;
use RoosterLMS\Invitations\InvitationRepository;
use RoosterLMS\Invitations\InvitationService;
use RoosterLMS\Invitations\InviteesTable;
use RoosterLMS\Spreadsheet\CsvWriter;

defined( 'ABSPATH' ) || exit;

class InvitationFunnelController extends Controller {

	public const ROUTES = array(
		'/invitations/(?P<id>\d+)/funnel' => array( 'GET' ),
	);

	private const CSV_BATCH = 500;

	public function register_routes(): void {
		$this->route(
			'/invitations/(?P<id>\d+)/funnel',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'funnel' ),
					'permission_callback' => array( $this, 'can_read' ),
					'args'                => array(
						'id'     => Args::id( __( 'Invitation ID.', 'rooster-lms' ) ),
						'format' => Args::choice( array( 'json', 'csv' ), 'json', __( 'json: the funnel; csv: every invitee with the answer and the outcome, as a download.', 'rooster-lms' ) ),
						'lang'   => Args::lang(),
					),
				),
			)
		);
	}

	public function can_read( \WP_REST_Request $request ) {
		$user = get_current_user_id();
		if ( $user <= 0 ) {
			return Errors::not_logged_in();
		}
		$inv = InvitationRepository::get( (int) $request->get_param( 'id' ) );
		return null !== $inv && InvitationKind::INTEREST !== $inv->kind && InvitationService::may_manage_invitation( $inv, $user ) ? true : Errors::not_found();
	}

	public function funnel( \WP_REST_Request $request ) {
		$id = self::int( $request, 'id' );
		if ( 'csv' === self::str( $request, 'format' ) ) {
			return \RoosterLMS\I18n\Switcher::with(
				self::lang( $request ),
				fn() => $this->csv( $id ),
				'user' !== $request->get_param( '_locale' )
			);
		}
		return $this->run(
			$request,
			static fn(): \WP_REST_Response => self::no_store( InvitationService::funnel( $id, Actor::admin( self::user() ) ) )
		);
	}

	private function csv( int $id ) {
		return $this->deliver(
			static function ( $out ) use ( $id ): void {
				$stream = null === $out ? fopen( 'php://output', 'wb' ) : $out; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- the download stream.
				if ( null === $out ) {
					nocache_headers();
					header( 'Content-Type: text/csv; charset=utf-8' );
					header( 'Content-Disposition: attachment; filename="invitation-' . $id . '-funnel.csv"' );
					header( 'X-Content-Type-Options: nosniff' );
				}
				$csv   = new CsvWriter( $stream, InvitationsController::csv_headers() );
				$after = 0;
				do {
					$rows = InviteesTable::export_rows( $id, $after, self::CSV_BATCH );
					$read = count( $rows );
					foreach ( $rows as $row ) {
						$csv->add_row( array_values( InviteesTable::cells( $row ) ) );
						$after = (int) $row['id'];
					}
				} while ( $read >= self::CSV_BATCH );
			}
		);
	}
}

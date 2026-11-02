<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Assessment\Reports\AnswersViews;
use RoosterLMS\Core\Clock;
use RoosterLMS\Domain\Services;
use RoosterLMS\Domain\Users;
use RoosterLMS\Feedback\FeedbackQuery;
use RoosterLMS\Orgs\OrgScope;
use RoosterLMS\Reports\Export\ExportFormat;
use RoosterLMS\Reports\Export\ExportToken;

defined( 'ABSPATH' ) || exit;

final class ReportExportsController extends Controller {

	public function register_routes(): void {
		$this->route(
			'/reports/(?P<kind>feedback|timing|favourites|answers)/exports',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create' ),
					'permission_callback' => array( $this, 'can_export' ),
					'args'                => array(
						'kind'       => Args::choice( array( 'feedback', 'timing', 'favourites', 'answers' ), 'feedback', __( 'Report.', 'rooster-lms' ) ) + array( 'required' => true ),
						'format'     => Args::choice( array_map( static fn( ExportFormat $f ): string => $f->value, ExportFormat::cases() ), ExportFormat::XLSX->value, __( 'File format.', 'rooster-lms' ) ),
						'org'        => Args::integer( __( 'Organisation (0 = every organisation).', 'rooster-lms' ), 0, null, 0 ),
						'cohort'     => Args::integer( __( 'Cohort (0 = all).', 'rooster-lms' ), 0, null, 0 ),
						'course_id'  => Args::integer( __( 'Course (feedback).', 'rooster-lms' ), 0, null, 0 ),
						'section_id' => Args::integer( __( 'Chapter (feedback; -1 = all, 0 = the course end).', 'rooster-lms' ), -1, null, -1 ),
						'category_id' => Args::integer( __( 'Category point (feedback; a module or programme completed; 0 = every point).', 'rooster-lms' ), 0, null, 0 ),
						'form_id'    => Args::integer( __( 'Feedback form (0 = all).', 'rooster-lms' ), 0, null, 0 ),
						'from'       => Args::day( __( 'From this day (feedback).', 'rooster-lms' ) ) + array( 'default' => '' ),
						'to'         => Args::day( __( 'Up to this day (feedback).', 'rooster-lms' ) ) + array( 'default' => '' ),
						'item_id'    => Args::integer( __( 'Quiz placement (timing).', 'rooster-lms' ), 0, null, 0 ),
						'user'       => Args::integer( __( 'One learner (timing, by learner).', 'rooster-lms' ), 0, null, 0 ),
						'group'      => Args::choice( array( 'question', 'learner', 'cohort' ), 'question', __( 'Rows per question, learner or cohort (timing).', 'rooster-lms' ) ),
						'days'       => Args::integer( __( 'The last days (favourites; 0 = all time).', 'rooster-lms' ), 0, 365, 0 ),
						'every'      => Args::integer( __( 'Every attempt (answers; 0 = each learner’s best).', 'rooster-lms' ), 0, 1, 0 ),
						'lang'       => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/reports/answers/print',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'print_answers' ),
					'permission_callback' => array( $this, 'can_print' ),
					'args'                => array(
						'item_id' => Args::integer( __( 'Quiz placement.', 'rooster-lms' ), 1, null, null ) + array( 'required' => true ),
						'org'     => Args::integer( __( 'Organisation (0 = every organisation).', 'rooster-lms' ), 0, null, 0 ),
						'cohort'  => Args::integer( __( 'Cohort (0 = all).', 'rooster-lms' ), 0, null, 0 ),
						'user'    => Args::integer( __( 'One learner (0 = all).', 'rooster-lms' ), 0, null, 0 ),
						'every'   => Args::integer( __( 'Every attempt (0 = each learner’s best).', 'rooster-lms' ), 0, 1, 0 ),
						'mode'    => Args::choice( array( 'answers', 'learners' ), 'answers', __( 'Each answer with its learners, or the learners with their answers.', 'rooster-lms' ) ),
						'lang'    => Args::lang(),
					),
				),
			)
		);
	}

	public function can_print( \WP_REST_Request $request ) {
		$user = self::user();
		if ( $user <= 0 ) {
			return Errors::not_logged_in();
		}
		return self::allowed( 'answers', self::query( $request ), $user ) ? true : Errors::forbidden();
	}

	public function print_answers( \WP_REST_Request $request ) {
		$query = self::query( $request );
		$mode  = self::str( $request, 'mode' );
		$user  = self::user();
		return $this->run(
			$request,
			fn() => $this->deliver(
				static function () use ( $query, $mode, $user ): void {
					$report = self::answers( $query, OrgScope::for_user( $user ) );
					nocache_headers();
					header( 'Content-Type: text/html; charset=utf-8' );
					header( 'X-Content-Type-Options: nosniff' );
					\RoosterLMS\Admin\AnswersPage::print_page( $report, \RoosterLMS\Admin\QuizScreens::names( array_keys( $report['learners'] ) ), 'learners' === $mode, (int) $query['item_id'] );
				}
			)
		);
	}

	private static function answers( array $q, OrgScope $scope ): array {
		return Services::answers_report()->read( (int) ( $q['item_id'] ?? 0 ), (int) ( $q['org'] ?? 0 ), (int) ( $q['cohort'] ?? 0 ), $scope, (int) ( $q['user'] ?? 0 ), ! empty( $q['every'] ) );
	}

	public function can_export( \WP_REST_Request $request ) {
		$user = self::user();
		if ( $user <= 0 ) {
			return Errors::not_logged_in();
		}
		return self::allowed( self::str( $request, 'kind' ), self::query( $request ), $user ) ? true : Errors::forbidden();
	}

	public function create( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ): \WP_REST_Response {
				$kind          = self::str( $request, 'kind' );
				$format        = ExportFormat::from( self::str( $request, 'format' ) );
				$query         = self::query( $request );
				$query['lang'] = $lang;
				$token         = ExportToken::issue_report( self::user(), $kind, $query, $format );
				return self::no_store(
					array(
						'url'        => DownloadRoute::url( 'export', '/exports/' . $token ),
						'expires_at' => gmdate( 'Y-m-d H:i:s', Clock::timestamp() + ExportToken::TTL ),
						'format'     => $format->value,
						'kind'       => $kind,
					)
				);
			}
		);
	}

	public static function allowed( string $kind, array $query, int $user ): bool {
		$scope = OrgScope::for_user( $user );
		$org   = (int) ( $query['org'] ?? 0 );
		if ( 'timing' === $kind || 'answers' === $kind ) {
			return Services::timing_report()->can_view( (int) ( $query['item_id'] ?? 0 ), $org, $scope );
		}
		if ( $org <= 0 ) {
			return $scope->is_site_wide() || Users::can( $user, 'rooster_lms_view_all_reports' );
		}
		return $scope->can_view_reports( $org );
	}

	public static function stream( array $verified, int $user, $out = null ): int {
		$q     = (array) $verified['query'];
		$scope = OrgScope::for_user( $user );
		if ( 'answers' === $verified['kind'] ) {
			$report = self::answers( $q, $scope );
			$names  = \RoosterLMS\Admin\QuizScreens::names( array_keys( $report['learners'] ) );
			$views  = ExportFormat::XLSX === $verified['format'] ? AnswersViews::VIEWS : array( 'learner' === ( $q['group'] ?? '' ) ? 'learners' : 'answers' );
			$sheets = array();
			foreach ( $views as $view ) {
				$sheets[] = array(
					'name'    => AnswersViews::labels()[ $view ],
					'columns' => AnswersViews::columns()[ $view ],
					'rows'    => AnswersViews::rows( $view, $report, $names ),
				);
			}
			return Services::report_export()->stream_sheets( 'quiz-answers-' . (int) ( $q['item_id'] ?? 0 ) . '-' . gmdate( 'Y-m-d' ), $sheets, $verified['format'], $out );
		}
		if ( 'timing' === $verified['kind'] ) {
			$rows = Services::timing_report()->rows( (string) ( $q['group'] ?? 'question' ), (int) ( $q['item_id'] ?? 0 ), (int) ( $q['org'] ?? 0 ), (int) ( $q['cohort'] ?? 0 ), $scope, (int) ( $q['user'] ?? 0 ) );
		} elseif ( 'favourites' === $verified['kind'] ) {
			$rows = ( new \RoosterLMS\Reports\FavouritesRatings( $scope, (int) ( $q['org'] ?? 0 ), (int) ( $q['days'] ?? 0 ) ) )->rows(
				array( \RoosterLMS\Admin\MA\Screen::class, 'course_titles' ),
				static fn( array $ids ): array => array() === $ids ? array() : Services::org_repo()->names( $ids, \RoosterLMS\I18n\Names::display_language() )
			);
		} else {
			$rows = Services::feedback_report()->rows( self::feedback_query( $q ), $scope );
		}
		return Services::report_export()->stream_rows( (string) $verified['kind'], $rows, $verified['format'], $out );
	}

	private static function query( \WP_REST_Request $request ): array {
		return array(
			'org'        => self::int( $request, 'org' ),
			'cohort'     => self::int( $request, 'cohort' ),
			'course_id'  => self::int( $request, 'course_id' ),
			'section_id' => (int) $request->get_param( 'section_id' ),
			'category_id' => self::int( $request, 'category_id' ),
			'form_id'    => self::int( $request, 'form_id' ),
			'from'       => self::str( $request, 'from' ),
			'to'         => self::str( $request, 'to' ),
			'item_id'    => self::int( $request, 'item_id' ),
			'user'       => self::int( $request, 'user' ),
			'group'      => self::str( $request, 'group' ),
			'days'       => self::int( $request, 'days' ),
			'every'      => self::int( $request, 'every' ),
		);
	}

	private static function feedback_query( array $q ): FeedbackQuery {
		$from = (string) ( $q['from'] ?? '' );
		$to   = (string) ( $q['to'] ?? '' );
		return new FeedbackQuery(
			(int) ( $q['org'] ?? 0 ),
			(int) ( $q['course_id'] ?? 0 ),
			(int) ( $q['section_id'] ?? -1 ),
			(int) ( $q['form_id'] ?? 0 ),
			(int) ( $q['cohort'] ?? 0 ),
			'' === $from ? null : $from . ' 00:00:00',
			'' === $to ? null : $to . ' 23:59:59',
			(int) ( $q['category_id'] ?? 0 )
		);
	}
}

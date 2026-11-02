<?php

namespace RoosterLMS\Live\Lesson;

use RoosterLMS\Admin\Request as AdminRequest;
use RoosterLMS\Blocks\Request as BlocksRequest;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\Live\Visibility;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Admin\Field;
use RoosterLMS\UI\Admin\Page;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class AttendancePage {

	public const SLUG = 'rooster-lms-live-attendance';

	public const PAGE = 'attendance_roster';

	private const LIVE_PAGE = 'live';

	private const CARDS = array(
		self::LIVE_PAGE => array( 'attendance', 'attendance_rule' ),
		self::PAGE      => array( 'lessons', 'completion' ),
	);

	public function register(): void {
		add_action( 'admin_menu', array( $this, 'menu' ), 30 );
		add_action( 'admin_post_' . RosterView::SAVE, array( self::class, 'save' ) );
		add_action( 'admin_post_' . RosterView::CSV, array( self::class, 'csv' ) );
		add_action( 'admin_post_' . RosterView::RULE, array( self::class, 'rule' ) );
	}

	public function menu(): void {
		add_submenu_page( '', __( 'Attendance', 'rooster-lms' ), __( 'Attendance', 'rooster-lms' ), Visibility::SCREEN_CAP, self::SLUG, \RoosterLMS\UI\Admin\Page::screen( array( $this, 'render' ) ) ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- the course post type's primitive (Core\Capabilities).
	}

	public static function url( int $occurrence_id = 0 ): string {
		if ( $occurrence_id <= 0 ) {
			return \RoosterLMS\Admin\AdminModule::page_url( \RoosterLMS\Admin\AdminModule::LIVE_SLUG, array( 'tab' => 'attendance' ) );
		}
		return add_query_arg(
			array(
				'page'       => self::SLUG,
				'occurrence' => $occurrence_id,
			),
			admin_url( 'admin.php' )
		);
	}

	public static function list_html( int $course = 0, string $page = self::LIVE_PAGE ): string {
		$cards  = self::CARDS[ $page ] ?? self::CARDS[ self::LIVE_PAGE ];
		$page   = isset( self::CARDS[ $page ] ) ? $page : self::LIVE_PAGE;
		$notice = self::notice();
		$html   = '';
		if ( $course > 0 && Services::live_visibility()->can_edit_course( $course, get_current_user_id() ) ) {
			$html  .= self::rule_card_html( $course, $page, $notice );
			$notice = '';
		}
		$empty = Card::empty_state_html(
			__( 'No live lessons in the last 60 days or the next 30.', 'rooster-lms' ),
			__( 'The live lessons whose attendance you may take appear here from 60 days before today to 30 days after.', 'rooster-lms' ),
			Ui::button(
				__( 'Add live session', 'rooster-lms' ),
				'outline',
				array(
					'href' => \RoosterLMS\Admin\LivePage::new_url(),
					'size' => 'sm',
				)
			)
		);
		$html .= Card::open_html( $page, $cards[0] ) . $notice;
		$html .= RosterView::paged_list( get_current_user_id(), 0, array( self::class, 'url' ), 'paged', remove_query_arg( array( 'paged', 'occurrence', 'qr' ) ), $empty );
		return $html . Card::close_html();
	}

	public static function rule_card_html( int $course_id, string $page = self::LIVE_PAGE, string $notice = '' ): string {
		$page  = isset( self::CARDS[ $page ] ) ? $page : self::LIVE_PAGE;
		$on    = AttendanceRules::required( $course_id );
		$html  = Card::open_html( $page, self::CARDS[ $page ][1], array( 'pin' => false ) ) . $notice;
		$html .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="rooster-lms-live-roster__rule" id="rooster-lms-live-roster-rule">'
			. '<input type="hidden" name="action" value="' . esc_attr( RosterView::RULE ) . '"><input type="hidden" name="course" value="' . esc_attr( (string) $course_id ) . '">'
			. wp_nonce_field( RosterView::RULE, '_wpnonce', true, false );
		$html .= Card::rows_html(
			array(
				Field::row(
					__( 'Attendance', 'rooster-lms' ),
					Ui::check( '<input type="checkbox" id="rooster-lms-attendance-required" name="required" value="1"' . checked( $on, true, false ) . ' aria-describedby="rooster-lms-attendance-required-help">', esc_html__( 'Attendance is required to complete a live lesson of this course', 'rooster-lms' ) ),
					__( 'Off: live lessons are optional for completion. On: a learner completes a live lesson by attending it (check-in or your marks).', 'rooster-lms' ),
					array(
						'id'      => 'rooster-lms-attendance-required-row',
						'help_id' => 'rooster-lms-attendance-required-help',
						'layout'  => 'check',
					)
				),
			)
		);
		$html .= '</form>' . Card::footer_html() . Ui::button(
			__( 'Save', 'rooster-lms' ),
			'primary',
			array(
				'type' => 'submit',
				'form' => 'rooster-lms-live-roster-rule',
			)
		);
		return $html . Card::close_html();
	}

	public function render(): void {
		$occurrence = BlocksRequest::int( 'occurrence' );
		$course     = BlocksRequest::int( 'course' );
		Page::open(
			self::PAGE,
			array(
				'pin'     => false,
				'actions' => $occurrence > 0 ? Ui::button(
					__( 'All live lessons', 'rooster-lms' ),
					'outline',
					array(
						'href' => self::url(),
						'size' => 'sm',
					)
				) : '',
				'class'   => 'rooster-lms-live-attendance',
			)
		);
		if ( $occurrence > 0 ) {
			$title = '';
			$html  = RosterView::roster( $occurrence, self::url( $occurrence ), BlocksRequest::int( 'qr' ) > 0, $title );
			Card::open(
				self::PAGE,
				'roster',
				array(
					'host'  => '' !== $html,
					'title' => '' !== $html ? $title : '',
				)
			);
			echo wp_kses( self::notice() . ( '' === $html ? Ui::notice( __( 'This roster is not available to you.', 'rooster-lms' ), 'warning' ) : $html ), Kses::admin() );
			if ( '' !== $html ) {
				Card::footer();
				echo wp_kses(
					Ui::button(
						__( 'Save attendance', 'rooster-lms' ),
						'primary',
						array(
							'type' => 'submit',
							'form' => RosterView::FORM_ID,
						)
					),
					Kses::admin()
				);
			}
			Card::close();
			$o = Services::live_session_repo()->occurrence( $occurrence );
			$s = null === $o ? null : Services::live_session_repo()->get( $o->session_id );
			if ( '' !== $html && null !== $o && null !== $s && ! $o->is_cancelled() && \RoosterLMS\Attendance\DoorAccess::may_scan( $s, get_current_user_id() ) ) {
				Card::open( self::PAGE, 'door' );
				echo wp_kses( \RoosterLMS\Attendance\DoorPage::instructions( $o->id ), Kses::admin() );
				Card::close();
			}
			if ( '' !== $html && null !== $s && $s->course_id > 0 && Services::live_visibility()->can_edit_course( $s->course_id, get_current_user_id() ) ) {
				echo wp_kses( self::rule_card_html( $s->course_id, self::PAGE ), Kses::admin() );
			}
		} else {
			echo wp_kses( self::list_html( $course, self::PAGE ), Kses::admin() );
		}
		Page::close();
	}

	public static function save(): void {
		AdminRequest::check_referer( RosterView::SAVE );
		$occurrence = AdminRequest::posted_int( 'occurrence' );
		$marks      = array();
		foreach ( AdminRequest::posted_array( 'marks' ) as $user_id => $slug ) {
			if ( is_scalar( $slug ) ) {
				$marks[ absint( $user_id ) ] = sanitize_key( (string) $slug );
			}
		}
		$key = 'attendance_saved';
		try {
			Roster::save( $occurrence, $marks, get_current_user_id() );
		} catch ( DomainError $e ) {
			$key = 'attendance_failed';
		}
		self::back( $key );
	}

	public static function csv(): void {
		AdminRequest::check_referer( RosterView::CSV );
		$occurrence = AdminRequest::posted_int( 'occurrence' );
		$roster     = Roster::for_viewer( $occurrence, get_current_user_id() );
		if ( null === $roster ) {
			wp_die( esc_html__( 'This roster is not available to you.', 'rooster-lms' ), '', array( 'response' => 403 ) );
		}
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="attendance-' . (int) $occurrence . '.csv"' );
		header( 'X-Content-Type-Options: nosniff' );
		\RoosterLMS\Core\Output::body( Roster::csv( $roster ) );
		exit;
	}

	public static function rule(): void {
		AdminRequest::check_referer( RosterView::RULE );
		$course = AdminRequest::posted_int( 'course' );
		$key    = 'attendance_rule_saved';
		try {
			AttendanceRules::set_course( $course, AdminRequest::posted_flag( 'required' ), Actor::admin( get_current_user_id() ) );
		} catch ( DomainError $e ) {
			$key = 'attendance_failed';
		}
		self::back( $key );
	}

	private static function back( string $key ): void {
		$back = (string) wp_get_referer();
		wp_safe_redirect( \RoosterLMS\Admin\View::sign( add_query_arg( 'rl_notice', $key, '' !== $back ? $back : self::url() ) ) );
		exit;
	}

	public static function notice(): string {
		return match ( BlocksRequest::key( 'rl_notice' ) ) {
			'attendance_saved' => Ui::notice( __( 'Attendance saved.', 'rooster-lms' ), 'success' ),
			'attendance_rule_saved' => Ui::notice( __( 'Completion rule saved.', 'rooster-lms' ), 'success' ),
			'attendance_failed' => Ui::notice( __( 'That could not be saved.', 'rooster-lms' ), 'destructive' ),
			default => '',
		};
	}
}

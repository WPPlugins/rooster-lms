<?php

namespace RoosterLMS\Admin\MA;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\AdminPost;
use RoosterLMS\Admin\Bulk;
use RoosterLMS\Admin\FeedbackFormsPage;
use RoosterLMS\Admin\MA\Tables\QaTable;
use RoosterLMS\Admin\MA\Tables\ReviewsTable;
use RoosterLMS\Admin\MA\Tables\WaitlistEntriesTable;
use RoosterLMS\Admin\MA\Tables\WaitlistsTable;
use RoosterLMS\Admin\Request;
use RoosterLMS\Admin\RowActions;
use RoosterLMS\Admin\StateViews;
use RoosterLMS\Community\DiscussionState;
use RoosterLMS\Community\ReviewState;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Routing\Urls;
use RoosterLMS\Spreadsheet\CsvWriter;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Admin\Page;
use RoosterLMS\UI\Admin\Tabs;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class CommunityPage {

	public const SLUG = 'rooster-lms-community';

	public const PAGE = 'community';

	public const CAP = 'edit_others_rooster_courses';

	public const QA_ACTION       = 'rooster_lms_w2_qa_action';
	public const QA_BULK         = 'rooster_lms_w2_qa_bulk';
	public const QA_OPEN         = 'rooster_lms_w2_qa_open';
	public const REVIEW_ACTION   = 'rooster_lms_w2_review_action';
	public const REVIEWS_BULK    = 'rooster_lms_w2_reviews_bulk';
	public const WAITLIST_REMOVE = 'rooster_lms_w2_waitlist_remove';
	public const WAITLIST_BULK   = 'rooster_lms_w2_waitlist_bulk';
	public const WAITLIST_CSV    = 'rooster_lms_w2_waitlist_csv';

	public const ACTIONS = array(
		self::QA_ACTION       => 'qa_action',
		self::QA_BULK         => 'qa_bulk',
		self::QA_OPEN         => 'qa_open',
		self::REVIEW_ACTION   => 'review_action',
		self::REVIEWS_BULK    => 'reviews_bulk',
		self::WAITLIST_REMOVE => 'waitlist_remove',
		self::WAITLIST_BULK   => 'waitlist_bulk',
		self::WAITLIST_CSV    => 'export_waitlist',
	);

	public const REPLY_DIALOG = 'rooster-lms-ma-reply-dialog';

	public const FEEDBACK_TAB = 'feedback';

	private const SUMMARY_LIMIT = 50;

	private const EXPORT_BATCH = 500;

	public static function url( array $args = array() ): string {
		return AdminModule::page_url( self::SLUG, $args );
	}

	public function render(): void {
		if ( ! current_user_can( self::CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- course editors' capability.
			wp_die( esc_html__( 'Sorry, you are not allowed to moderate the course community.', 'rooster-lms' ), '', array( 'response' => 403 ) );
		}
		$qa      = StateViews::counts( Db::table( 'discussions' ) );
		$reviews = StateViews::counts( Db::table( 'course_reviews' ) );
		$tabs    = array(
			'qa'        => array(
				'label' => __( 'Questions and answers', 'rooster-lms' ),
				'count' => $qa[ DiscussionState::PENDING->value ] ?? 0,
			),
			'reviews'   => array(
				'label' => __( 'Reviews', 'rooster-lms' ),
				'count' => $reviews[ ReviewState::PENDING->value ] ?? 0,
			),
			'waitlists' => __( 'Waitlists', 'rooster-lms' ),
		);
		$feedback = current_user_can( FeedbackFormsPage::CAP ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- a Rooster site capability.
		if ( $feedback ) {
			$tabs[ self::FEEDBACK_TAB ] = __( 'Feedback forms', 'rooster-lms' );
		} elseif ( self::FEEDBACK_TAB === Request::key( 'tab' ) ) {
			AdminPost::require_cap( FeedbackFormsPage::CAP );
		}
		$tab     = Tabs::current( $tabs, array( 'default' => 'qa' ) );
		$course  = 'waitlists' === $tab ? Request::int( 'course' ) : 0;
		$options = array( 'class' => 'rooster-lms-ma-community' );
		if ( self::FEEDBACK_TAB === $tab ) {
			$options['actions'] = FeedbackFormsPage::header_actions();
		}
		Page::open( self::PAGE, $options );
		Tabs::strip( self::PAGE, $tabs, $tab, array( 'pin' => 0 === $course ) );
		if ( 'reviews' === $tab ) {
			$this->render_reviews( $reviews );
		} elseif ( 'waitlists' === $tab ) {
			$this->render_waitlists( $course );
		} elseif ( self::FEEDBACK_TAB === $tab ) {
			( new FeedbackFormsPage() )->render_body( self::PAGE, self::url( array( 'tab' => self::FEEDBACK_TAB ) ), self::FEEDBACK_TAB . '_' );
		} else {
			$this->render_qa( $qa );
		}
		Page::close();
	}

	private function render_qa( array $counts ): void {
		$state = DiscussionState::from_slug( Request::key( 'qa_state' ) );
		$items = array(
			'all' => array(
				'label' => __( 'All', 'rooster-lms' ),
				'count' => array_sum( $counts ) - ( $counts[ DiscussionState::TRASHED->value ] ?? 0 ),
			),
		);
		foreach ( DiscussionState::cases() as $case ) {
			$items[ $case->slug() ] = array(
				'label' => $case->label(),
				'count' => $counts[ $case->value ] ?? 0,
			);
		}
		$views = StateViews::table( self::url( array( 'tab' => 'qa' ) ), 'qa_state', $items, null === $state ? 'all' : $state->slug() );
		Card::open( self::PAGE, 'qa', array( 'flush' => true ) );
		DataTable::display( ( new QaTable() )->with_context( null === $state ? array() : array( 'state' => $state->value ) )->with_views( $views ) );
		Card::close();
	}

	public static function qa_actions( array $row ): array {
		$id       = (int) $row['id'];
		$state    = DiscussionState::tryFrom( (int) $row['state'] ) ?? DiscussionState::VISIBLE;
		$question = 0 === (int) $row['parent_id'];
		$items    = array();
		$do       = static fn( string $label, string $op, bool $destructive = false ): array => RowActions::action( $label, self::QA_ACTION, $id, array( 'do' => $op ), '', $destructive );
		if ( DiscussionState::VISIBLE !== $state && DiscussionState::TRASHED !== $state ) {
			$items[] = $do( __( 'Approve', 'rooster-lms' ), 'approve' );
		}
		if ( DiscussionState::VISIBLE === $state || DiscussionState::PENDING === $state ) {
			$items[] = $do( __( 'Hide', 'rooster-lms' ), 'hide' );
		}
		if ( DiscussionState::TRASHED === $state ) {
			$items[] = $do( __( 'Restore', 'rooster-lms' ), 'approve' );
		}
		if ( $question && DiscussionState::TRASHED !== $state ) {
			$items[] = 1 === (int) $row['pinned'] ? $do( __( 'Unpin', 'rooster-lms' ), 'unpin' ) : $do( __( 'Pin', 'rooster-lms' ), 'pin' );
		}
		if ( ! $question && DiscussionState::TRASHED !== $state ) {
			$items[] = 1 === (int) $row['is_answer'] ? $do( __( 'Not the answer', 'rooster-lms' ), 'unanswer' ) : $do( __( 'Mark as the answer', 'rooster-lms' ), 'answer' );
		}
		if ( DiscussionState::TRASHED !== $state ) {
			$items[] = $do( __( 'Trash', 'rooster-lms' ), 'trash', true );
		}
		$items[] = RowActions::link( __( 'Open in the lesson', 'rooster-lms' ), RowActions::url( self::QA_OPEN, $id ), false, 'view' );
		return $items;
	}

	public function qa_action(): void {
		$id   = AdminPost::verify( self::QA_ACTION, self::CAP );
		$back = AdminPost::back( self::url( array( 'tab' => 'qa' ) ) );
		$op   = Request::posted_key( 'do' );
		$key  = AdminPost::attempt(
			static function () use ( $id, $op ): string {
				self::moderate_post( $id, $op );
				return 'w2_saved';
			}
		)[0];
		AdminPost::redirect( $back, $key );
	}

	public static function moderate_post( int $id, string $op ): void {
		$args = match ( $op ) {
			'approve' => array( DiscussionState::VISIBLE, null, null ),
			'hide' => array( DiscussionState::HIDDEN, null, null ),
			Bulk::TRASH => array( DiscussionState::TRASHED, null, null ),
			'pin' => array( null, true, null ),
			'unpin' => array( null, false, null ),
			'answer' => array( null, null, true ),
			'unanswer' => array( null, null, false ),
			default => null,
		};
		if ( null === $args ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'op' ) );
		}
		Services::discussions()->moderate( get_current_user_id(), $id, $args[0], $args[1], $args[2] );
	}

	public function qa_bulk(): void {
		$request = Bulk::read( self::QA_BULK, self::CAP );
		$back    = AdminPost::back( self::url( array( 'tab' => 'qa' ) ) );
		$op      = $request['op'];
		if ( ! in_array( $op, array( 'approve', 'hide', Bulk::TRASH ), true ) || array() === $request['ids'] ) {
			AdminPost::redirect( $back, 'nothing_changed' );
		}
		Screen::bulk_run( $request['ids'], static fn( int $id ) => self::moderate_post( $id, $op ), $back );
	}

	public function qa_open(): void {
		$id  = AdminPost::verify( self::QA_OPEN, self::CAP );
		$row = Services::discussions()->get( $id );
		$url = '';
		if ( null !== $row ) {
			$item = (int) Db::value( 'SELECT id FROM %i WHERE course_id = %d AND unit_id = %d', Db::table( 'items' ), (int) $row['course_id'], (int) $row['unit_id'] );
			$url  = $item > 0 ? Urls::item_url( (int) $row['course_id'], $item ) : '';
		}
		if ( '' === $url ) {
			AdminPost::redirect( AdminPost::back( self::url( array( 'tab' => 'qa' ) ) ), ErrorCode::NOT_FOUND->value );
			return;
		}
		wp_safe_redirect( \RoosterLMS\Admin\View::sign( add_query_arg( 'rl_tab', 'qa', $url ) . '#rooster-lms-qa-' . $id ) );
		exit;
	}

	private function render_reviews( array $counts ): void {
		$state = ReviewState::from_slug( Request::key( 'review_state' ) );
		$items = array(
			'all' => array(
				'label' => __( 'All', 'rooster-lms' ),
				'count' => array_sum( $counts ) - ( $counts[ ReviewState::TRASHED->value ] ?? 0 ),
			),
		);
		foreach ( ReviewState::cases() as $case ) {
			$items[ $case->slug() ] = array(
				'label' => $case->label(),
				'count' => $counts[ $case->value ] ?? 0,
			);
		}
		$views = StateViews::table( self::url( array( 'tab' => 'reviews' ) ), 'review_state', $items, null === $state ? 'all' : $state->slug() );
		Card::open( self::PAGE, 'reviews', array( 'flush' => true ) );
		DataTable::display( ( new ReviewsTable() )->with_context( null === $state ? array() : array( 'state' => $state->value ) )->with_views( $views ) );
		Card::close();
		$this->render_summary();
		$help = __( 'Shown under the review on the course page. Leave it empty to remove the reply.', 'rooster-lms' );
		$body = Ui::kit_markup()
			? Ui::kit_fields(
				(string) Ui::kit_field(
					__( 'Reply', 'rooster-lms' ),
					'<textarea class="' . esc_attr( Ui::textarea_class() ) . '" id="rooster-lms-ma-reply" name="reply" rows="6" maxlength="5000" dir="auto" aria-describedby="rooster-lms-ma-reply-help"></textarea>',
					array(
						'for'  => 'rooster-lms-ma-reply',
						'help' => $help,
					)
				)
			)
			: '<p class="rooster-lms-field"><label class="rooster-lms-field__label" for="rooster-lms-ma-reply">' . esc_html__( 'Reply', 'rooster-lms' ) . '</label>'
			. '<textarea class="rooster-lms-input" id="rooster-lms-ma-reply" name="reply" rows="6" maxlength="5000" dir="auto"></textarea></p>'
			. '<p class="rooster-lms-field__help">' . esc_html( $help ) . '</p>';
		echo wp_kses( Ui::dialog( self::REPLY_DIALOG, __( 'Reply to the review', 'rooster-lms' ), $body, __( 'Save the reply', 'rooster-lms' ) ), Kses::admin() );
	}

	private function render_summary(): void {
		$rows = Db::rows(

				'SELECT course_id, SUM( state = %d ) AS approved, SUM( state = %d ) AS pending, SUM( state = %d ) AS rejected, AVG( CASE WHEN state = %d THEN rating END ) AS average FROM %i GROUP BY course_id ORDER BY pending DESC, approved DESC, course_id DESC LIMIT %d',
				ReviewState::APPROVED->value,
				ReviewState::PENDING->value,
				ReviewState::REJECTED->value,
				ReviewState::APPROVED->value,
				Db::table( 'course_reviews' ),
				self::SUMMARY_LIMIT

		);
		Card::open( self::PAGE, 'review_summary' );
		if ( array() === $rows ) {
			Card::empty_state( __( 'No reviews yet', 'rooster-lms' ), __( 'Each course\'s average and counts appear here once learners review it.', 'rooster-lms' ) );
			Card::close();
			return;
		}
		$titles = Screen::course_titles( array_map( static fn( array $r ): int => (int) $r['course_id'], $rows ) );
		$body   = '';
		foreach ( $rows as $row ) {
			$id    = (int) $row['course_id'];
			$avg   = null === $row['average'] ? null : (float) $row['average'];
			$link  = self::url(
				array(
					'tab'    => 'reviews',
					'course' => $id,
				)
			);
			$body .= '<tr data-course="' . esc_attr( (string) $id ) . '"><td><a href="' . esc_url( $link ) . '">' . esc_html( $titles[ $id ] ?? '#' . $id ) . '</a></td>'
				. '<td>' . ( null === $avg ? '—' : Screen::stars( (int) round( $avg ) ) . ' ' . esc_html( number_format_i18n( $avg, 2 ) ) ) . '</td>'
				. '<td>' . esc_html( number_format_i18n( (int) $row['approved'] ) ) . '</td>'
				. '<td>' . esc_html( number_format_i18n( (int) $row['pending'] ) ) . '</td>'
				. '<td>' . esc_html( number_format_i18n( (int) $row['rejected'] ) ) . '</td></tr>';
		}
		DataTable::display_bare(
			array(
				__( 'Course', 'rooster-lms' ),
				__( 'Average', 'rooster-lms' ),
				new \RoosterLMS\UI\Column( 'approved', __( 'Approved', 'rooster-lms' ), false, 'end' ),
				new \RoosterLMS\UI\Column( 'pending', __( 'Awaiting approval', 'rooster-lms' ), false, 'end' ),
				new \RoosterLMS\UI\Column( 'rejected', __( 'Rejected', 'rooster-lms' ), false, 'end' ),
			),
			$body,
			'rooster-lms-ma-review-summary',
			__( 'Reviews per course', 'rooster-lms' )
		);
		Card::close();
	}

	public static function review_actions( array $row ): array {
		$id    = (int) $row['id'];
		$state = ReviewState::tryFrom( (int) $row['state'] ) ?? ReviewState::PENDING;
		$do    = static fn( string $label, string $op, string $confirm = '', bool $destructive = false ): array => RowActions::action( $label, self::REVIEW_ACTION, $id, array( 'do' => $op ), $confirm, $destructive );
		$items = array();
		if ( ReviewState::APPROVED !== $state ) {
			$items[] = $do( ReviewState::TRASHED === $state ? __( 'Restore and approve', 'rooster-lms' ) : __( 'Approve', 'rooster-lms' ), 'approve' );
		}
		if ( ReviewState::PENDING === $state || ReviewState::APPROVED === $state ) {
			$items[] = $do( __( 'Reject', 'rooster-lms' ), 'reject' );
		}
		if ( ReviewState::TRASHED !== $state ) {
			$items[] = $do( __( 'Trash', 'rooster-lms' ), Bulk::TRASH, '', true );
		} else {
			$items[] = $do( __( 'Delete permanently', 'rooster-lms' ), Bulk::DELETE, __( 'Delete this review permanently? This cannot be undone.', 'rooster-lms' ), true );
		}
		return $items;
	}

	public static function reply_button( array $row ): string {
		$reply = (string) ( $row['reply'] ?? '' );
		$class = Ui::kit_markup() ? 'rooster-admin-table__action' : 'button-link';
		return '<button type="button" class="' . esc_attr( $class ) . ' rooster-lms-ma-reply-open" data-rl-ma-open="' . esc_attr( self::REPLY_DIALOG ) . '" data-rl-ma-save="' . esc_attr( 'reviews/' . (int) $row['id'] ) . '" data-rl-ma-method="PATCH" data-rl-ma-values="' . esc_attr( (string) wp_json_encode( array( 'reply' => $reply ) ) ) . '">'
			. esc_html( '' === $reply ? __( 'Reply', 'rooster-lms' ) : __( 'Edit the reply', 'rooster-lms' ) ) . '</button>';
	}

	public function review_action(): void {
		$id   = AdminPost::verify( self::REVIEW_ACTION, self::CAP );
		$back = AdminPost::back( self::url( array( 'tab' => 'reviews' ) ) );
		$op   = Request::posted_key( 'do' );
		$key  = AdminPost::attempt(
			static function () use ( $id, $op ): string {
				self::moderate_review( $id, $op );
				return Bulk::DELETE === $op ? 'object_deleted' : 'w2_saved';
			}
		)[0];
		AdminPost::redirect( $back, $key );
	}

	public static function moderate_review( int $id, string $op ): void {
		$user = get_current_user_id();
		if ( Bulk::DELETE === $op ) {
			Services::reviews()->delete( $user, $id );
			return;
		}
		$state = match ( $op ) {
			'approve' => ReviewState::APPROVED,
			'reject' => ReviewState::REJECTED,
			Bulk::TRASH => ReviewState::TRASHED,
			default => null,
		};
		if ( null === $state ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'op' ) );
		}
		Services::reviews()->moderate( $user, $id, $state );
	}

	public function reviews_bulk(): void {
		$request = Bulk::read( self::REVIEWS_BULK, self::CAP );
		$back    = AdminPost::back( self::url( array( 'tab' => 'reviews' ) ) );
		$op      = $request['op'];
		if ( ! in_array( $op, array( 'approve', 'reject', Bulk::TRASH ), true ) || array() === $request['ids'] ) {
			AdminPost::redirect( $back, 'nothing_changed' );
		}
		Screen::bulk_run( $request['ids'], static fn( int $id ) => self::moderate_review( $id, $op ), $back );
	}

	private function render_waitlists( int $course ): void {
		if ( $course <= 0 ) {
			Card::open( self::PAGE, 'waitlists', array( 'flush' => true ) );
			DataTable::display( new WaitlistsTable() );
			Card::close();
			return;
		}
		$counts = Services::waitlist()->counts( $course );
		$all    = (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE course_id = %d', Db::table( 'course_waitlist' ), $course );
		$view   = (int) array_search( Request::key( 'wl_view' ), WaitlistEntriesTable::VIEWS, true );
		$base   = self::url(
			array(
				'tab'    => 'waitlists',
				'course' => $course,
			)
		);
		$views  = StateViews::table(
			$base,
			'wl_view',
			array(
				'all'         => array(
					'label' => __( 'All', 'rooster-lms' ),
					'count' => $all,
				),
				'confirmed'   => array(
					'label' => __( 'Confirmed', 'rooster-lms' ),
					'count' => $counts['confirmed'],
				),
				'unconfirmed' => array(
					'label' => __( 'Not confirmed yet', 'rooster-lms' ),
					'count' => $counts['pending'],
				),
				'notified'    => array(
					'label' => __( 'Told at launch', 'rooster-lms' ),
					'count' => $counts['notified'],
				),
			),
			0 === $view ? 'all' : WaitlistEntriesTable::VIEWS[ $view ]
		);
		$title  = Screen::course_titles( array( $course ) )[ $course ] ?? '#' . $course;
		Card::open(
			self::PAGE,
			'waitlist',
			array(
				'flush'   => true,
				/* translators: %s: a course title. */
				'title'   => sprintf( __( 'Waitlist of “%s”', 'rooster-lms' ), $title ),
				'actions' => Ui::button(
					__( 'All waitlists', 'rooster-lms' ),
					'outline',
					array(
						'href' => self::url( array( 'tab' => 'waitlists' ) ),
						'size' => 'sm',
					)
				),
			)
		);
		DataTable::display(
			( new WaitlistEntriesTable() )->with_context(
				array(
					'course' => $course,
					'view'   => $view,
				)
			)->with_views( $views )
		);
		if ( ! WaitlistEntriesTable::shows_email() ) {
			Card::footer();
			Card::note( __( 'Guests are shown by their entry number; only administrators see their e-mail addresses.', 'rooster-lms' ) );
		}
		Card::close();
	}

	public static function remove_entry( int $id ): void {
		$row = Db::row( 'SELECT id, course_id, user_id, token FROM %i WHERE id = %d', Db::table( 'course_waitlist' ), $id );
		if ( null === $row ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		if ( (int) $row['user_id'] > 0 ) {
			Services::waitlist()->leave_user( (int) $row['user_id'], (int) $row['course_id'] );
			return;
		}
		if ( '' === (string) $row['token'] || 0 === Services::waitlist()->leave_token( (string) $row['token'] ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'entry' ) );
		}
	}

	public function waitlist_remove(): void {
		$id  = AdminPost::verify( self::WAITLIST_REMOVE, self::CAP );
		$key = AdminPost::attempt(
			static function () use ( $id ): string {
				self::remove_entry( $id );
				return 'object_deleted';
			}
		)[0];
		AdminPost::redirect( AdminPost::back( self::url( array( 'tab' => 'waitlists' ) ) ), $key );
	}

	public function waitlist_bulk(): void {
		$request = Bulk::read( self::WAITLIST_BULK, self::CAP );
		$back    = AdminPost::back( self::url( array( 'tab' => 'waitlists' ) ) );
		if ( 'remove' !== $request['op'] || array() === $request['ids'] ) {
			AdminPost::redirect( $back, 'nothing_changed' );
		}
		Screen::bulk_run( $request['ids'], static fn( int $id ) => self::remove_entry( $id ), $back );
	}

	public static function export_url( int $course ): string {
		return RowActions::url( self::WAITLIST_CSV, $course );
	}

	public function export_waitlist(): void {
		$course = AdminPost::verify( self::WAITLIST_CSV, self::CAP );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="waitlist-' . $course . '.csv"' );
		header( 'X-Content-Type-Options: nosniff' );
		self::write_waitlist( $course, fopen( 'php://output', 'wb' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- the download stream.
		exit;
	}

	public static function write_waitlist( int $course, $out ): void {
		$email = WaitlistEntriesTable::shows_email();
		$csv   = new CsvWriter( $out, array( __( 'Entry', 'rooster-lms' ), __( 'Person', 'rooster-lms' ), __( 'Account ID', 'rooster-lms' ), __( 'Status', 'rooster-lms' ), __( 'Language', 'rooster-lms' ), __( 'Joined', 'rooster-lms' ), __( 'Told at launch', 'rooster-lms' ) ) );
		$after = 0;
		do {
			$rows = Db::rows( 'SELECT id, user_id, email, lang, confirmed_at, created_at, notified_at FROM %i WHERE course_id = %d AND id > %d ORDER BY id LIMIT %d', Db::table( 'course_waitlist' ), $course, $after, self::EXPORT_BATCH );
			$names = Screen::names( array_filter( array_map( static fn( array $r ): int => (int) $r['user_id'], $rows ) ) );
			foreach ( $rows as $row ) {
				$csv->add_row(
					array(
						(int) $row['id'],
						WaitlistEntriesTable::person( $row, $names, $email ),
						(int) $row['user_id'],
						WaitlistEntriesTable::status( $row ),
						(string) $row['lang'],
						(string) $row['created_at'],
						(string) ( $row['notified_at'] ?? '' ),
					)
				);
				$after = (int) $row['id'];
			}
		} while ( count( $rows ) >= self::EXPORT_BATCH );
	}
}

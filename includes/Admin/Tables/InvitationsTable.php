<?php

namespace RoosterLMS\Admin\Tables;

defined( 'ABSPATH' ) || exit;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\Bulk;
use RoosterLMS\Admin\Invitations\InvitationsTab;
use RoosterLMS\Admin\JobRolesPage;
use RoosterLMS\Admin\OrgAssessments;
use RoosterLMS\Admin\RowActions;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Core\Clock;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Invitations\Invitation;
use RoosterLMS\Invitations\InvitationKind;
use RoosterLMS\Invitations\InvitationRepository;
use RoosterLMS\Invitations\InvitationService;
use RoosterLMS\Invitations\InvitationState;
use RoosterLMS\Invitations\InviteeOutcome;
use RoosterLMS\Invitations\YesAction;
use RoosterLMS\Live\Occurrence;
use RoosterLMS\Live\Schedule;
use RoosterLMS\Live\SessionState;
use RoosterLMS\Live\Visibility;
use RoosterLMS\Orgs\OrgScope;
use RoosterLMS\UI\BulkAction;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Filter;
use RoosterLMS\UI\TablePage;
use RoosterLMS\UI\TableQuery;
use RoosterLMS\UI\Ui;

final class InvitationsTable extends AdminTable {

	public const ID = 'admin.invitations';

	public const VIEW_IDS = array(
		'live'    => 1,
		'courses' => 2,
		'cohorts' => 3,
		'all'     => 4,
	);

	public const STATES = array(
		'draft'     => InvitationState::DRAFT,
		'scheduled' => InvitationState::SCHEDULED,
		'sending'   => InvitationState::SENDING,
		'sent'      => InvitationState::SENT,
		'cancelled' => InvitationState::CANCELLED,
	);

	public const COURSE_LIMIT = 500;

	private array $counts = array();

	private ?array $course_choices = null;

	private ?SqlPart $scope = null;

	public function id(): string {
		return self::ID;
	}

	protected function slug(): string {
		return AdminModule::LIVE_SLUG;
	}

	public function view(): string {
		$by = array_flip( self::VIEW_IDS );
		return $by[ $this->ctx( 'view' ) ] ?? 'live';
	}

	protected function page_args(): array {
		$args = array( 'tab' => InvitationsTab::TAB );
		if ( 'live' !== $this->view() ) {
			$args[ InvitationsTab::VIEW_ARG ] = $this->view();
		}
		return $args;
	}

	public function columns(): array {
		return array(
			new Column( 'title', __( 'Invitation', 'rooster-lms' ), false, 'start', false ),
			new Column( 'target', __( 'For', 'rooster-lms' ), true ),
			new Column( 'kind', __( 'Kind', 'rooster-lms' ) ),
			new Column( 'state', __( 'State', 'rooster-lms' ) ),
			new Column( 'sent', __( 'Sent', 'rooster-lms' ), true ),
			new Column( 'yes', __( 'Yes', 'rooster-lms' ), false, 'end' ),
			new Column( 'no', __( 'No', 'rooster-lms' ), false, 'end' ),
			new Column( 'maybe', __( 'Maybe', 'rooster-lms' ), false, 'end' ),
			new Column( 'none', __( 'No answer', 'rooster-lms' ), false, 'end' ),
			new Column( 'outcome', __( 'Outcome', 'rooster-lms' ) ),
		);
	}

	public function default_order(): array {
		return 'live' === $this->view() ? array( 'target', 'desc' ) : array( 'created', 'desc' );
	}

	public function filters(): array {
		$states = array( '' => __( 'Any state', 'rooster-lms' ) );
		foreach ( self::STATES as $slug => $state ) {
			$states[ $slug ] = self::state_label( $state );
		}
		$courses = array( '' => __( 'All courses', 'rooster-lms' ) );
		foreach ( $this->course_choices() as $id => $title ) {
			$courses[ (string) $id ] = $title;
		}
		return array(
			new Filter( 'state', __( 'State', 'rooster-lms' ), $states ),
			new Filter( 'course', __( 'Course', 'rooster-lms' ), $courses ),
			new Filter(
				'when',
				__( 'Date', 'rooster-lms' ),
				array(
					''         => __( 'Any time', 'rooster-lms' ),
					'upcoming' => __( 'Upcoming', 'rooster-lms' ),
					'past'     => __( 'Past', 'rooster-lms' ),
				)
			),
		);
	}

	public function local_filters(): array {
		return array(
			'state'  => array(),
			'course' => array(),
		);
	}

	public function filter_values( mixed $row ): array {
		if ( ! is_array( $row ) ) {
			return array();
		}
		$state  = array_search( InvitationState::tryFrom( (int) ( $row['state'] ?? 0 ) ), self::STATES, true );
		$course = (int) ( $row['course_id'] ?? 0 );
		return array(
			'state'  => is_string( $state ) ? array( $state ) : array(),
			'course' => $course > 0 ? array( (string) $course ) : array(),
		);
	}

	public function local_sorts(): array {
		return array(
			'target' => array(
				'type' => 'date',
				'tie'  => 'dir',
			),
			'sent'   => array(
				'type' => 'date',
				'tie'  => 'dir',
			),
		);
	}

	public function sort_values( mixed $row ): array {
		if ( ! is_array( $row ) ) {
			return array();
		}
		return array(
			'_id'    => (int) $row['id'],
			'target' => $row['rl_starts'] ?? null,
			'sent'   => $row['sent_at'] ?? null,
		);
	}

	public function search_label(): string {
		return __( 'Search invitations', 'rooster-lms' );
	}

	public function kind(): string {
		return 'list';
	}

	public function caption(): string {
		return __( 'Invitations', 'rooster-lms' );
	}

	public function empty_text( bool $filtered ): string {
		if ( $filtered ) {
			return __( 'No invitations match these filters.', 'rooster-lms' );
		}
		return match ( $this->view() ) {
			'courses' => __( 'No invitation to a whole course yet.', 'rooster-lms' ),
			'cohorts' => __( 'No invitation to join a cohort yet.', 'rooster-lms' ),
			'all' => __( 'No invitation yet. Start one with "New invitation".', 'rooster-lms' ),
			default => __( 'No invitation to a live lesson date yet. Start one with "New invitation".', 'rooster-lms' ),
		};
	}

	public function bulk(): array {
		return array( new BulkAction( 'stop', __( 'Stop', 'rooster-lms' ), 'destructive', __( 'Stop the selected invitations? Nothing more is sent and their links stop working.', 'rooster-lms' ) ) );
	}

	public function bulk_fields(): array {
		return Bulk::fields( InvitationsTab::BULK );
	}

	public function table_class(): string {
		return 'rooster-lms-invitations-table';
	}

	public function can_view( int $user_id, array $context ): bool {
		return self::user_can( $user_id, Visibility::SCREEN_CAP ) || self::user_can( $user_id, Visibility::STANDALONE_CAP );
	}

	public static function state_label( InvitationState $state ): string {
		return match ( $state ) {
			InvitationState::DRAFT => __( 'Draft', 'rooster-lms' ),
			InvitationState::SCHEDULED => __( 'Scheduled', 'rooster-lms' ),
			InvitationState::SENDING => __( 'Sending', 'rooster-lms' ),
			InvitationState::SENT => __( 'Sent', 'rooster-lms' ),
			InvitationState::CANCELLED => __( 'Stopped', 'rooster-lms' ),
		};
	}

	private function scope_sql(): SqlPart {
		if ( null !== $this->scope ) {
			return $this->scope;
		}
		global $wpdb;
		$user      = get_current_user_id();
		$site_wide = self::user_can( $user, Visibility::STANDALONE_CAP );
		$managed   = $site_wide ? null : OrgScope::for_user( $user )->org_ids( OrgScope::MANAGE_MASK );
		if ( $site_wide || self::user_can( $user, 'edit_others_rooster_courses' ) ) {
			$courses = SqlPart::of( 'v.course_id > 0' );
		} else {
			$courses = SqlPart::of(
				'v.course_id > 0 AND ( v.course_id IN ( SELECT co2.id FROM %i co2 JOIN %i p ON p.ID = co2.home_post_id WHERE p.post_type = %s AND p.post_author = %d ) OR v.course_id IN ( SELECT cs.course_id FROM %i cs WHERE cs.user_id = %d ) )',
				Db::table( 'courses' ),
				$wpdb->posts,
				PostTypes::COURSE,
				$user,
				Db::table( 'course_staff' ),
				$user
			);
		}
		if ( null === $managed ) {
			$cohort_ok = '1=1';
			$cohorts   = '( v.course_id = 0 AND v.target_cohort_id > 0 )';
		} elseif ( array() === $managed ) {
			$cohort_ok = 'c.id IS NULL';
			$cohorts   = '1=0';
		} else {
			$in        = implode( ',', array_map( 'intval', $managed ) );
			$cohort_ok = '( c.id IS NULL OR c.org_id IN (' . $in . ') )';
			$cohorts   = '( v.course_id = 0 AND c.org_id IN (' . $in . ') )';
		}
		$this->scope = SqlPart::of( '( ( ' )->add( $courses )->add( ' AND ( v.target_cohort_id = 0 OR ' . $cohort_ok . ' ) ) OR ' . $cohorts . ' )' );
		return $this->scope;
	}

	private function title_sql( ObjectType $type, string $column ): SqlPart {
		global $wpdb;
		$lang                  = Switcher::current();
		$default               = Names::default_language();
		list( $alias, $field ) = explode( '.', $column, 2 );
		return SqlPart::of(
			'( SELECT p.post_title FROM %i op JOIN %i p ON p.ID = op.post_id JOIN %i ob ON ob.id = op.object_id WHERE op.object_type = %d AND op.object_id = %i.%i ORDER BY ( op.lang = %s ) DESC, ( op.lang = %s ) DESC, ( op.post_id = ob.home_post_id ) DESC LIMIT 1 )',
			Db::table( 'object_posts' ),
			$wpdb->posts,
			ObjectType::COURSE === $type ? Db::table( 'courses' ) : Db::table( 'units' ),
			$type->value,
			$alias,
			$field,
			$lang,
			$default
		);
	}

	private function course_choices(): array {
		if ( null !== $this->course_choices ) {
			return $this->course_choices;
		}
		global $wpdb;
		$rows                 = Db::rows(
			SqlPart::of( 'SELECT /* outside-tx */ DISTINCT v.course_id, ' )->add( $this->title_sql( ObjectType::COURSE, 'v.course_id' ) )->add( ' AS rl_title FROM ' )->add( SqlPart::of( '%i v LEFT JOIN %i c ON c.id = v.target_cohort_id WHERE v.course_id > 0 AND v.kind <> %d AND ', Db::table( 'invitations' ), Db::table( 'cohorts' ), InvitationKind::INTEREST->value ) )->add( $this->scope_sql() )->add( SqlPart::of( ' ORDER BY rl_title, v.course_id LIMIT %d', self::COURSE_LIMIT ) )
		);
		$this->course_choices = array();
		foreach ( $rows as $row ) {
			$this->course_choices[ (int) $row['course_id'] ] = self::title_text( $row['rl_title'] ?? null, ObjectType::COURSE, (int) $row['course_id'] );
		}
		$asked = $this->ctx( 'course' );
		if ( $asked > 0 && ! isset( $this->course_choices[ $asked ] ) && InvitationService::may_manage( $asked, get_current_user_id() ) ) {
			$course                         = Services::course_repo()->get( $asked );
			$this->course_choices[ $asked ] = self::title_text( null === $course ? null : get_post_field( 'post_title', $course->home_post_id ), ObjectType::COURSE, $asked );
		}
		return $this->course_choices;
	}

	private static function title_text( $raw, ObjectType $type, int $id ): string {
		if ( null === $raw ) {
			return ObjectType::COURSE === $type
				/* translators: %d: course ID. */
				? sprintf( __( 'Unavailable course #%d', 'rooster-lms' ), $id )
				/* translators: %d: lesson ID. */
				: sprintf( __( 'Unavailable lesson #%d', 'rooster-lms' ), $id );
		}
		$title = trim( wp_strip_all_tags( html_entity_decode( (string) $raw, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
		return '' !== $title ? $title : __( '(no title)', 'rooster-lms' );
	}

	private function where( TableQuery $q ): SqlPart {
		global $wpdb;
		$now   = Clock::now();
		$parts = array( SqlPart::of( 'v.kind <> %d', InvitationKind::INTEREST->value ), $this->scope_sql() );
		switch ( $this->view() ) {
			case 'courses':
				$parts[] = SqlPart::of( 'v.course_id > 0 AND v.unit_id = 0' );
				break;
			case 'cohorts':
				$parts[] = SqlPart::of( 'v.course_id = 0 AND v.target_cohort_id > 0' );
				break;
			case 'all':
				break;
			default:
				$parts[] = SqlPart::of( 'v.unit_id > 0' );
				break;
		}
		$state = (string) $q->filter( 'state' );
		if ( isset( self::STATES[ $state ] ) ) {
			$parts[] = SqlPart::of( 'v.state = %d', self::STATES[ $state ]->value );
		}
		$course = (int) $q->filter( 'course' );
		if ( $course > 0 ) {
			$parts[] = SqlPart::of( 'v.course_id = %d', $course );
		}
		$when = (string) $q->filter( 'when' );
		if ( 'upcoming' === $when ) {
			$parts[] = SqlPart::of( '( COALESCE( o.ends_at, v.rsvp_until ) IS NULL OR COALESCE( o.ends_at, v.rsvp_until ) > %s )', $now );
		} elseif ( 'past' === $when ) {
			$parts[] = SqlPart::of( 'COALESCE( o.ends_at, v.rsvp_until ) <= %s', $now );
		}
		if ( '' !== $q->search ) {
			$like    = '%' . $wpdb->esc_like( $q->search ) . '%';
			$parts[] = SqlPart::of(
				'( v.subject LIKE %s OR EXISTS ( SELECT 1 FROM %i op JOIN %i p ON p.ID = op.post_id WHERE op.object_type = %d AND op.object_id = v.course_id AND p.post_title LIKE %s ) OR ( v.unit_id > 0 AND EXISTS ( SELECT 1 FROM %i op2 JOIN %i p2 ON p2.ID = op2.post_id WHERE op2.object_type = %d AND op2.object_id = v.unit_id AND p2.post_title LIKE %s ) ) )',
				$like,
				Db::table( 'object_posts' ),
				$wpdb->posts,
				ObjectType::COURSE->value,
				$like,
				Db::table( 'object_posts' ),
				$wpdb->posts,
				ObjectType::UNIT->value,
				$like
			);
		}
		return SqlPart::join( ' AND ', $parts );
	}

	public function page( TableQuery $q ): TablePage {
		global $wpdb;
		$dir   = 'desc' === $q->order ? 'DESC' : 'ASC';
		$order = match ( $q->orderby ) {
			'target' => 'o.starts_at IS NULL, o.starts_at ' . $dir . ', v.id ' . $dir,
			'sent' => 'v.sent_at IS NULL, v.sent_at ' . $dir . ', v.id ' . $dir,
			default => 'v.id ' . $dir,
		};
		$from  = SqlPart::of( ' FROM %i v LEFT JOIN %i o ON o.id = v.occurrence_id LEFT JOIN %i s ON s.id = o.session_id LEFT JOIN %i c ON c.id = v.target_cohort_id LEFT JOIN %i co ON co.id = v.course_id WHERE ', Db::table( 'invitations' ), Db::table( 'live_occurrences' ), Db::table( 'live_sessions' ), Db::table( 'cohorts' ), Db::table( 'courses' ) )->add( $this->where( $q ) );
		$this->course_choices();
		$select = SqlPart::of( 'SELECT /* outside-tx */ v.*, o.starts_at AS rl_starts, o.ends_at AS rl_ends, o.state AS rl_occ_state, s.timezone AS rl_tz, s.state AS rl_session_state, c.name AS rl_cohort, c.org_id AS rl_cohort_org, co.home_post_id AS rl_home_post, ' )->add( $this->title_sql( ObjectType::COURSE, 'v.course_id' ) )->add( ' AS rl_course_title, ' )->add( $this->title_sql( ObjectType::UNIT, 'v.unit_id' ) )->add( ' AS rl_unit_title' );
		$rows   = Db::rows( $select->add( $from )->add( ' ORDER BY ' . $order )->add( SqlPart::of( ' LIMIT %d OFFSET %d', $q->per_page, $q->offset() ) ) );
		$total  = $this->counted( $q, count( $rows ), static fn(): int => (int) Db::value( SqlPart::of( 'SELECT COUNT(*)' )->add( $from ) ) );
		$rows   = $this->guard( $rows );
		$ids    = array_map( static fn( array $row ): int => (int) $row['id'], $rows );
		$this->counts = array() === $ids ? array() : InvitationRepository::counts_many( $ids );
		return new TablePage( $rows, $total );
	}

	private function guard( array $rows ): array {
		$user = get_current_user_id();
		if ( array() === $rows || self::user_can( $user, Visibility::STANDALONE_CAP ) || self::user_can( $user, 'edit_others_rooster_courses' ) ) {
			return $rows;
		}
		$courses = array_values( array_unique( array_filter( array_map( static fn( array $row ): int => (int) $row['course_id'], $rows ) ) ) );
		if ( array() !== $courses ) {
			Services::course_repo()->get_many( $courses );
			$posts = array_values( array_unique( array_filter( array_map( static fn( array $row ): int => (int) ( $row['rl_home_post'] ?? 0 ), $rows ) ) ) );
			if ( array() !== $posts ) {
				_prime_post_caches( $posts, false, false );
			}
		}
		$cohorts = array_values( array_unique( array_filter( array_map( static fn( array $row ): int => (int) $row['target_cohort_id'], $rows ) ) ) );
		if ( array() !== $cohorts ) {
			Services::cohort_repo()->get_many( $cohorts );
		}
		return array_values( array_filter( $rows, static fn( array $row ): bool => InvitationService::may_manage_invitation( Invitation::from_row( $row ), $user ) ) );
	}

	public function row( mixed $row ): string {
		if ( ! is_array( $row ) ) {
			return '';
		}
		$inv    = Invitation::from_row( $row );
		$counts = $this->counts[ $inv->id ] ?? InvitationRepository::counts_many( array() );
		$counts = is_array( $counts ) && isset( $counts['answers'] ) ? $counts : array(
			'total'        => 0,
			'sent_current' => 0,
			'answers'      => array(
				'yes'   => 0,
				'no'    => 0,
				'maybe' => 0,
				'none'  => 0,
			),
			'funnel'       => array(),
		);
		$title  = self::title_of( $inv );
		$view   = InvitationsTab::view_url( $inv->id );
		$cell   = '<a class="row-title" href="' . esc_url( $view ) . '">' . esc_html( $title ) . '</a>' . RowActions::html( $this->row_actions( $inv ) );
		return sprintf(
			'<tr data-invitation="%1$d" data-state="%2$s">%3$s<td>%4$s</td><td>%5$s</td><td>%6$s</td><td>%7$s</td><td>%8$s</td><td>%9$s</td><td>%10$s</td><td>%11$s</td><td>%12$s</td><td>%13$s</td></tr>',
			$inv->id,
			esc_attr( $inv->state->slug() ),
			DataTable::check_cell( $inv->id, JobRolesPage::select_label( $title ) ),
			$cell,
			$this->target_html( $inv, $row ),
			esc_html( InvitationKind::RSVP === $inv->kind ? __( 'RSVP', 'rooster-lms' ) : __( 'E-mail to earlier learners', 'rooster-lms' ) ),
			self::state_html( $inv ),
			self::sent_html( $inv, $counts ),
			esc_html( number_format_i18n( (int) $counts['answers']['yes'] ) ),
			esc_html( number_format_i18n( (int) $counts['answers']['no'] ) ),
			esc_html( number_format_i18n( (int) $counts['answers']['maybe'] ) ),
			esc_html( number_format_i18n( (int) $counts['answers']['none'] ) ),
			esc_html( self::outcome_text( $inv, $counts ) )
		);
	}

	public static function title_of( Invitation $inv ): string {
		if ( InvitationKind::RSVP !== $inv->kind ) {
			return __( 'E-mail to earlier learners', 'rooster-lms' );
		}
		if ( '' !== $inv->subject ) {
			return $inv->subject;
		}
		/* translators: %d: invitation number. */
		return sprintf( __( 'Invitation %d', 'rooster-lms' ), $inv->id );
	}

	private function row_actions( Invitation $inv ): array {
		$actions = array( RowActions::link( _x( 'Open', 'action', 'rooster-lms' ), InvitationsTab::view_url( $inv->id ), false, 'view' ) );
		$live    = InvitationKind::RSVP === $inv->kind && ! $inv->is_cancelled();
		if ( $live && InvitationState::DRAFT === $inv->state ) {
			$actions[] = RowActions::link( __( 'Edit', 'rooster-lms' ), InvitationsTab::view_url( $inv->id, true ), false, 'edit' );
		}
		$actions[] = RowActions::link( __( 'Export CSV', 'rooster-lms' ), InvitationsTab::export_url( $inv->id ), false, 'export' );
		if ( $live ) {
			$actions[] = array( 'key' => 'stop' ) + RowActions::action( __( 'Stop', 'rooster-lms' ), InvitationsTab::STOP, $inv->id, array( InvitationsTab::VIEW_ARG => $this->view() ), __( 'Stop this invitation? Nothing more is sent and its links stop working.', 'rooster-lms' ), true );
		}
		return $actions;
	}

	private function target_html( Invitation $inv, array $row ): string {
		$html = '';
		if ( $inv->is_cohort_only() ) {
			$name = '' !== (string) ( $row['rl_cohort'] ?? '' ) ? (string) $row['rl_cohort'] : '#' . $inv->target_cohort_id;
			$org  = (int) ( $row['rl_cohort_org'] ?? 0 );
			$link = $org > 0 ? OrgAssessments::tab_url( $org, array( 'cohort' => $inv->target_cohort_id ) ) : '';
			$html = '' !== $link ? '<a href="' . esc_url( $link ) . '">' . esc_html( $name ) . '</a>' : esc_html( $name );
			return $html . '<br /><span class="description">' . esc_html__( 'Joining the cohort', 'rooster-lms' ) . '</span>';
		}
		$course = self::title_text( $row['rl_course_title'] ?? null, ObjectType::COURSE, $inv->course_id );
		if ( $inv->unit_id > 0 ) {
			$html  = esc_html( self::title_text( $row['rl_unit_title'] ?? null, ObjectType::UNIT, $inv->unit_id ) );
			$when  = self::when_text( (string) ( $row['rl_starts'] ?? '' ), (string) ( $row['rl_tz'] ?? '' ) );
			$html .= '' !== $when ? ' <span class="rooster-lms-live-when">' . esc_html( $when ) . '</span>' : '';
			if ( $inv->occurrence_id > 0 && ( Occurrence::CANCELLED === (int) ( $row['rl_occ_state'] ?? 0 ) || SessionState::CANCELLED->value === (int) ( $row['rl_session_state'] ?? 0 ) ) ) {
				$html .= ' ' . Ui::badge( __( 'Cancelled', 'rooster-lms' ), 'destructive sm' );
			} elseif ( $inv->occurrence_id > 0 && null === ( $row['rl_starts'] ?? null ) ) {
				$html .= ' ' . Ui::badge( __( 'Date removed', 'rooster-lms' ), 'warning sm' );
			}
			$html .= '<br /><span class="description">' . esc_html( $course ) . '</span>';
		} else {
			$html = esc_html( $course );
		}
		if ( $inv->target_cohort_id > 0 && YesAction::JOIN_COHORT === $inv->yes_action ) {
			$name  = '' !== (string) ( $row['rl_cohort'] ?? '' ) ? (string) $row['rl_cohort'] : '#' . $inv->target_cohort_id;
			$html .= '<br /><span class="description">' . esc_html( sprintf( /* translators: %s: cohort name. */ __( 'A "yes" joins the cohort %s.', 'rooster-lms' ), $name ) ) . '</span>';
		}
		return $html;
	}

	public static function when_text( string $starts_at, string $timezone ): string {
		if ( '' === $starts_at ) {
			return '';
		}
		$ts = strtotime( $starts_at . ' UTC' );
		if ( false === $ts ) {
			return '';
		}
		$zone   = Schedule::is_zone( $timezone ) ? new \DateTimeZone( $timezone ) : new \DateTimeZone( 'UTC' );
		$format = (string) get_option( 'date_format', 'Y-m-d' ) . ' ' . (string) get_option( 'time_format', 'H:i' );
		return wp_date( $format, $ts, $zone ) . ' (' . str_replace( '_', ' ', $zone->getName() ) . ')';
	}

	public static function state_html( Invitation $inv ): string {
		$tone = match ( $inv->state ) {
			InvitationState::DRAFT => 'secondary',
			InvitationState::SCHEDULED => 'info',
			InvitationState::SENDING => 'warning',
			InvitationState::SENT => 'success',
			InvitationState::CANCELLED => 'mono',
		};
		$html = Ui::badge( self::state_label( $inv->state ), $tone . ' sm' );
		if ( InvitationState::SCHEDULED === $inv->state && '' !== $inv->scheduled_at ) {
			/* translators: %s: date and time. */
			$html .= '<br /><span class="description">' . esc_html( sprintf( __( 'Sends on %s', 'rooster-lms' ), \RoosterLMS\Admin\PolicyForm::local_text( $inv->scheduled_at ) ) ) . '</span>';
		}
		return $html;
	}

	private static function sent_html( Invitation $inv, array $counts ): string {
		$erased = (int) ( $counts['erased'] ?? 0 );
		/* translators: %s: number of people. */
		$note = $erased > 0 ? '<br /><span class="description">' . esc_html( sprintf( _n( '%s person did not get it (data erased)', '%s people did not get it (data erased)', $erased, 'rooster-lms' ), number_format_i18n( $erased ) ) ) . '</span>' : '';
		if ( '' === $inv->sent_at ) {
			return '<span class="rooster-lms-muted">' . esc_html__( 'Not sent', 'rooster-lms' ) . '</span>' . $note;
		}
		return esc_html( \RoosterLMS\Admin\PolicyForm::local_text( $inv->sent_at ) ) . '<br /><span class="description">'
			/* translators: 1: people who have the current version, 2: people invited. */
			. esc_html( sprintf( __( '%1$s of %2$s have it', 'rooster-lms' ), number_format_i18n( (int) ( $counts['sent_current'] ?? 0 ) ), number_format_i18n( (int) ( $counts['total'] ?? 0 ) ) ) ) . '</span>' . $note;
	}

	private static function outcome_text( Invitation $inv, array $counts ): string {
		$funnel = InvitationService::funnel_of( $inv, $counts );
		if ( $funnel['attended'] <= 0 ) {
			return '—';
		}
		$label = match ( $funnel['outcome_kind'] ) {
			InviteeOutcome::JOINED->slug() => __( 'joined', 'rooster-lms' ),
			InviteeOutcome::ENROLLED->slug() => __( 'enrolled', 'rooster-lms' ),
			default => __( 'attended', 'rooster-lms' ),
		};
		$share = $funnel['invited'] > 0 ? ' (' . number_format_i18n( round( 100 * $funnel['attended'] / $funnel['invited'] ) ) . ' %)' : '';
		return number_format_i18n( $funnel['attended'] ) . ' ' . $label . $share;
	}
}

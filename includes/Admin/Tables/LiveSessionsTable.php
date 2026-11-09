<?php

namespace RoosterLMS\Admin\Tables;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\Bulk;
use RoosterLMS\UI\BulkAction;
use RoosterLMS\Admin\JobRolesPage;
use RoosterLMS\Admin\RowActions;
use RoosterLMS\Admin\CurriculumMetaBox;
use RoosterLMS\Admin\EditLanguage;
use RoosterLMS\Admin\LivePage;
use RoosterLMS\Admin\NameFields;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Core\Clock;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Live\Occurrence;
use RoosterLMS\Live\Placement;
use RoosterLMS\Live\Presenter;
use RoosterLMS\Live\ProviderKey;
use RoosterLMS\Live\Recurrence;
use RoosterLMS\Live\Session;
use RoosterLMS\Live\SessionRepository;
use RoosterLMS\Live\SessionState;
use RoosterLMS\Live\Visibility;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Filter;
use RoosterLMS\UI\TablePage;
use RoosterLMS\UI\TableQuery;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class LiveSessionsTable extends AdminTable {

	public const ID = 'admin.live-sessions';

	public const VIEW_IDS = array(
		'upcoming'    => 1,
		'running'     => 2,
		'past'        => 3,
		'unscheduled' => 4,
		'trash'       => 5,
	);

	private array $state = array();

	private array $labels = array(
		'titles'    => array(),
		'when'      => array(),
		'orgs'      => array(),
		'courses'   => array(),
		'units'     => array(),
		'org_names' => array(),
	);

	private ?array $course_choices = null;

	private ?array $org_choices = null;

	public function id(): string {
		return self::ID;
	}

	protected function slug(): string {
		return AdminModule::LIVE_SLUG;
	}

	public function view(): string {
		$id = $this->ctx( 'view' );
		$by = array_flip( self::VIEW_IDS );
		return $by[ $id ] ?? 'upcoming';
	}

	protected function page_args(): array {
		return array( 'view' => $this->view() );
	}

	public function language(): string {
		return NameFields::multilingual() ? NameFields::language() : '';
	}

	private function titles_language(): string {
		return '' !== $this->language() ? $this->language() : Switcher::current();
	}

	public function columns(): array {
		return EditLanguage::with_column(
			array(
				new Column( 'title', __( 'Title', 'rooster-lms' ), false, 'start', false ),
				new Column( 'when', 'past' === $this->view() ? __( 'Last time', 'rooster-lms' ) : __( 'When', 'rooster-lms' ), true ),
				new Column( 'duration', __( 'Duration', 'rooster-lms' ), true, 'end' ),
				new Column( 'recurrence', __( 'Repeats', 'rooster-lms' ), true ),
				new Column( 'provider', __( 'Provider', 'rooster-lms' ), true ),
				new Column( 'placement', __( 'Placement', 'rooster-lms' ), true ),
				new Column( 'orgs', __( 'Organisations', 'rooster-lms' ) ),
				new Column( 'actions', __( 'Actions', 'rooster-lms' ), false, 'start', false, true, false, true ),
			),
			'title'
		);
	}

	public function filters(): array {
		$providers = array( '' => __( 'Any provider', 'rooster-lms' ) );
		foreach ( ProviderKey::cases() as $key ) {
			$providers[ $key->slug() ] = LivePage::provider_label( $key );
		}
		$courses = array( '' => __( 'All courses', 'rooster-lms' ) );
		foreach ( $this->course_choices() as $id => $entry ) {
			$courses[ (string) $id ] = $entry['title'];
		}
		$filters = array(
			new Filter( 'provider', __( 'Provider', 'rooster-lms' ), $providers ),
			new Filter( 'course', __( 'Course', 'rooster-lms' ), $courses ),
		);
		if ( self::user_can( get_current_user_id(), Visibility::STANDALONE_CAP ) ) {
			$orgs                = array( '' => __( 'Any organisation', 'rooster-lms' ) );
			$this->org_choices ??= Services::org_repo()->names_page( 0, LivePage::ORG_LIMIT, \RoosterLMS\I18n\Names::display_language() );
			foreach ( $this->org_choices as $id => $name ) {
				$orgs[ (string) $id ] = $name;
			}
			$filters[] = new Filter( 'org', __( 'Organisation', 'rooster-lms' ), $orgs );
		}
		return $filters;
	}

	private function course_choices(): array {
		if ( null === $this->course_choices ) {
			$this->course_choices = Services::posts()->titles( ObjectType::COURSE, Services::course_repo()->reportable_ids( CurriculumMetaBox::COURSE_LIMIT ), Switcher::current() );
		}
		return $this->course_choices;
	}

	public function local_filters(): array {
		return array(
			'provider' => array(),
			'course'   => array(),
		);
	}

	public function filter_values( mixed $row ): array {
		if ( ! $row instanceof Session ) {
			return array();
		}
		return array(
			'provider' => array( $row->provider->slug() ),
			'course'   => $row->course_id > 0 ? array( (string) $row->course_id ) : array(),
		);
	}

	public function local_sorts(): array {
		$sorts = array();
		foreach ( array(
			'when'       => 'date',
			'duration'   => 'number',
			'recurrence' => 'text',
			'provider'   => 'number',
			'placement'  => 'number',
		) as $key => $type ) {
			$sorts[ $key ] = array(
				'type' => $type,
				'tie'  => 'dir',
			);
		}
		return $sorts;
	}

	public function sort_values( mixed $row ): array {
		if ( ! $row instanceof Session ) {
			return array();
		}
		return array(
			'_id'        => $row->id,
			'when'       => $row->starts_at,
			'duration'   => $row->duration_min,
			'recurrence' => $row->rrule,
			'provider'   => $row->provider->value,
			'placement'  => $row->placement->value,
		);
	}

	public function search_label(): string {
		return __( 'Search titles', 'rooster-lms' );
	}

	public function kind(): string {
		return 'list';
	}

	public function caption(): string {
		return __( 'Live sessions', 'rooster-lms' );
	}

	public function empty_text( bool $filtered ): string {
		if ( $filtered ) {
			return __( 'No live sessions match these filters.', 'rooster-lms' );
		}
		return match ( $this->view() ) {
			'running' => __( 'No live session is running now.', 'rooster-lms' ),
			'past' => __( 'No past live sessions yet.', 'rooster-lms' ),
			'unscheduled' => __( 'Every live session has a date.', 'rooster-lms' ),
			'trash' => __( 'The trash is empty.', 'rooster-lms' ),
			default => __( 'No upcoming live sessions. Add one with "Add live session".', 'rooster-lms' ),
		};
	}

	public function bulk(): array {
		if ( 'trash' === $this->view() ) {
			return Bulk::standard( 'trash' );
		}
		$trash = Bulk::item( Bulk::TRASH );
		return array( new BulkAction( $trash->key, $trash->label, $trash->variant, LivePage::trash_question_many() ) );
	}

	public function bulk_fields(): array {
		return Bulk::fields( LivePage::BULK );
	}

	public function table_class(): string {
		return 'rooster-lms-live-table';
	}

	public function can_view( int $user_id, array $context ): bool {
		return self::user_can( $user_id, Visibility::SCREEN_CAP ) || self::user_can( $user_id, Visibility::STANDALONE_CAP );
	}

	public function page( TableQuery $q ): TablePage {
		$now    = new \DateTimeImmutable( '@' . Clock::timestamp() );
		$view   = $this->view();
		$result = Services::live_session_repo()->list_for_admin(
			get_current_user_id(),
			array(
				'view'     => $view,
				'provider' => (string) $q->filter( 'provider' ),
				'course'   => (int) $q->filter( 'course' ),
				'org'      => (int) $q->filter( 'org' ),
				'search'   => $q->search,
				'orderby'  => $q->orderby,
				'order'    => $q->order,
			),
			$now,
			$q->per_page,
			$q->offset()
		);
		$rows   = $result['rows'];
		if ( array() !== $rows ) {
			$repo    = Services::live_session_repo();
			$ids     = array_map( static fn( Session $s ): int => $s->id, $rows );
			$orgs    = $repo->org_ids_many( $ids );
			$org_ids = array();
			foreach ( $orgs as $list ) {
				$org_ids = array_merge( $org_ids, $list );
			}
			$names        = array() === $org_ids ? array() : Services::org_repo()->names( array_values( array_unique( $org_ids ) ), \RoosterLMS\I18n\Names::display_language() );
			$activities   = array_filter( $rows, static fn( Session $s ): bool => Placement::ACTIVITY === $s->placement && $s->unit_id > 0 );
			$lang         = $this->titles_language();
			$this->labels = array(
				'titles'    => $repo->titles( $rows, $lang ),
				'when'      => 'past' === $view ? $repo->last_occurrences( $ids, $now ) : $repo->next_occurrences( $ids, $now ),
				'orgs'      => $orgs,
				'courses'   => Services::posts()->titles( ObjectType::COURSE, array_map( static fn( Session $s ): int => $s->course_id, $rows ), $lang ),
				'units'     => array() === $activities ? array() : Services::posts()->titles( ObjectType::UNIT, array_map( static fn( Session $s ): int => $s->unit_id, $activities ), $lang ),
				'org_names' => $names,
			);
			$own = array_filter( $rows, static fn( Session $s ): bool => Placement::LESSON !== $s->placement );
			if ( array() !== $own && array() !== NameFields::column_languages() ) {
				$this->state = EditLanguage::state( TextObject::LIVE_SESSION, array_filter( $repo->titles( $own, \RoosterLMS\I18n\Names::default_language() ) ) );
			}
		}
		return new TablePage( $rows, $q->known_total ?? $result['total'] );
	}

	public function search_text( mixed $row ): string {
		if ( ! $row instanceof Session ) {
			return '';
		}
		return self::search_text_of( Services::live_session_repo()->search_texts( array( $row ) )[ $row->id ] ?? array() );
	}

	public function row( mixed $row ): string {
		if ( ! $row instanceof Session ) {
			return '';
		}
		$title = $this->labels['titles'][ $row->id ] ?? SessionRepository::fallback_title();
		$edit  = LivePage::edit_url( $row->id );
		$cell = SessionState::TRASHED === $row->state
			? '<strong>' . esc_html( $title ) . '</strong>'
			: '<a class="row-title" href="' . esc_url( EditLanguage::link( $edit ) ) . '">' . esc_html( $title ) . '</a>';
		if ( SessionState::CANCELLED === $row->state ) {
			$cell .= ' ' . ( Ui::kit_badge( __( 'Cancelled', 'rooster-lms' ), 'destructive sm' ) ?? '<span class="rooster-lms-badge rooster-lms-badge--sm rooster-lms-badge--destructive">' . esc_html__( 'Cancelled', 'rooster-lms' ) . '</span>' );
		}
		if ( ! empty( $row->option( 'remote_cleanup_failed' ) ) ) {
			$why   = __( 'Rooster could not remove the earlier meeting from its provider: see the session.', 'rooster-lms' );
			$cell .= ' ' . ( Ui::kit_badge( __( 'Meeting not removed', 'rooster-lms' ), 'warning sm', array( 'attrs' => array( 'title' => $why ) ) ) ?? '<span class="rooster-lms-badge rooster-lms-badge--sm rooster-lms-badge--warning" title="' . esc_attr( $why ) . '">' . esc_html__( 'Meeting not removed', 'rooster-lms' ) . '</span>' );
		}
		$cell .= RowActions::html( $this->row_actions( $row, $this->labels['when'][ $row->id ] ?? null ) );
		return sprintf(
			'<tr data-live-session="%1$d" data-state="%2$s" data-rl-text="%13$s">%12$s<td>%3$s</td>%11$s<td>%4$s</td><td>%5$s</td><td>%6$s</td><td>%7$s</td><td>%8$s</td><td>%9$s</td><td>%10$s</td></tr>',
			(int) $row->id,
			esc_attr( $row->state->slug() ),
			$cell,
			LivePage::when_html( $row, $this->labels['when'][ $row->id ] ?? null ),
			esc_html( LivePage::duration_text( $row->duration_min ) ),
			esc_html( Recurrence::summary( $row->rrule, $row->timezone ) ),
			esc_html( LivePage::provider_label( $row->provider ) ),
			$this->placement_html( $row ),
			$this->orgs_html( $row ),
			$this->actions_html( $row ),
			Placement::LESSON === $row->placement && array() !== NameFields::column_languages() ? '<td></td>' : EditLanguage::cell( $this->state, $row->id, $edit ),
			DataTable::check_cell( $row->id, JobRolesPage::select_label( $title ) ),
			esc_attr( $this->search_text( $row ) )
		);
	}

	private function row_actions( Session $s, ?Occurrence $next = null ): array {
		if ( SessionState::TRASHED === $s->state ) {
			return array(
				RowActions::restore( LivePage::RESTORE, $s->id ),
				RowActions::delete_permanently_link(
					AdminModule::page_url(
						AdminModule::LIVE_SLUG,
						array(
							'view'               => 'trash',
							LivePage::DELETE_ARG => $s->id,
						)
					)
				),
			);
		}
		$actions = array( RowActions::edit( EditLanguage::link( LivePage::edit_url( $s->id ) ) ) );
		if ( $s->is_active() && $s->placement->in_course() && $s->course_id > 0 && $s->unit_id > 0 ) {
			$actions[] = RowActions::link( __( 'Invite', 'rooster-lms' ), \RoosterLMS\Admin\Invitations\InvitationsTab::invite_url( $s->course_id, $s->unit_id, null !== $next && ! $next->is_cancelled() ? $next->id : 0 ), false, 'invite' );
		}
		if ( $s->is_active() ) {
			$actions[] = array( 'key' => 'cancel' ) + RowActions::action( __( 'Cancel', 'rooster-lms' ), LivePage::CANCEL, $s->id, array( 'view' => $this->view() ), LivePage::cancel_question(), true );
		}
		$actions[] = array( 'key' => 'trash' ) + RowActions::action(
			__( 'Trash', 'rooster-lms' ),
			LivePage::TRASH,
			$s->id,
			array(),
			LivePage::trash_question( $s ),
			true
		);
		return $actions;
	}

	private function placement_html( Session $s ): string {
		$course = $this->labels['courses'][ $s->course_id ]['title'] ?? '';
		return match ( $s->placement ) {
			Placement::LESSON => esc_html__( 'A lesson of its own', 'rooster-lms' ) . '<br /><span class="description">' . esc_html( $course ) . '</span>',
			Placement::ACTIVITY => esc_html(
				sprintf(
					/* translators: %s: lesson title. */
					__( 'Activity of "%s"', 'rooster-lms' ),
					$this->labels['units'][ $s->unit_id ]['title'] ?? ''
				)
			) . '<br /><span class="description">' . esc_html( $course ) . '</span>',
			default => esc_html__( 'Standalone', 'rooster-lms' ),
		};
	}

	private function orgs_html( Session $s ): string {
		$ids = $this->labels['orgs'][ $s->id ] ?? array();
		if ( array() === $ids ) {
			return '<span class="rooster-lms-muted">' . esc_html( $s->placement->in_course() ? __( 'The course\'s learners', 'rooster-lms' ) : __( 'Every logged-in user', 'rooster-lms' ) ) . '</span>';
		}
		$names = array();
		foreach ( $ids as $id ) {
			$names[] = $this->labels['org_names'][ $id ] ?? '#' . $id;
		}
		return esc_html( implode( ', ', $names ) );
	}

	private function actions_html( Session $s ): string {
		$html = '';
		if ( $s->is_active() ) {
			$link = Services::live_sessions()->join_url( $s, get_current_user_id() );
			if ( '' !== $link ) {
				$html .= Ui::button(
					__( 'Copy join link', 'rooster-lms' ),
					'outline',
					array(
						'size'                => 'sm',
						'class'               => 'rooster-lms-live-copy',
						'data-rl-live-copy'   => $link,
						'data-rl-live-copied' => __( 'Copied', 'rooster-lms' ),
						'title'               => __( 'Copies the meeting\'s join link (never the host link), to share with participants.', 'rooster-lms' ),
					)
				);
			}
			if ( $s->is_scheduled() ) {
				$html .= Ui::button(
					__( 'Add to calendar', 'rooster-lms' ),
					'outline',
					array(
						'size' => 'sm',
						'href' => Presenter::ics_url( $s ),
					)
				);
			}
		}
		return '<div class="rooster-lms-live-actions">' . $html . '</div>';
	}
}

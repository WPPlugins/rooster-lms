<?php

namespace RoosterLMS\Admin\Tables;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\Bulk;
use RoosterLMS\Admin\OrgAssessments;
use RoosterLMS\Admin\PolicyForm;
use RoosterLMS\Admin\RowActions;
use RoosterLMS\Admin\Structure\Pickers;
use RoosterLMS\Admin\Structure\ScreenScope;
use RoosterLMS\Admin\Structure\UnitPaths;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Fold;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Orgs\Cohort;
use RoosterLMS\Orgs\CohortKind;
use RoosterLMS\Orgs\CohortWords;
use RoosterLMS\Orgs\OrgStatus;
use RoosterLMS\Orgs\OrgUnitRepository;
use RoosterLMS\Orgs\UnitLabels;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Filter;
use RoosterLMS\UI\TablePage;
use RoosterLMS\UI\TableQuery;

defined( 'ABSPATH' ) || exit;

final class CohortsTable extends AdminTable {

	public const ID = 'admin.cohorts';

	public const VIEW_ARG = 'status';

	public const BULK_ACTION = 'rooster_lms_cohorts_bulk';

	public const KINDS = array(
		'course_intake' => CohortKind::COURSE_INTAKE,
		'programme'     => CohortKind::PROGRAMME,
	);

	private ?array $facets = null;

	private ?array $titles = null;

	private array $paths = array();

	private array $zones = array();

	public function id(): string {
		return self::ID;
	}

	protected function slug(): string {
		return AdminModule::COHORTS_SLUG;
	}

	protected function page_args(): array {
		return $this->archived() ? array( self::VIEW_ARG => 'archived' ) : array();
	}

	public function mode(): string {
		return 'none';
	}

	public function search_live(): bool {
		return true;
	}

	public function archived(): bool {
		return $this->ctx( 'archived' ) > 0;
	}

	public function org(): int {
		$org = $this->ctx( 'org' );
		return $org > 0 ? $org : Pickers::only_org();
	}

	private function many_orgs(): bool {
		return 0 === Pickers::only_org();
	}

	public function view_counts(): array {
		$state = $this->facets()['state'];
		return array(
			'active'   => (int) ( $state[ Cohort::ACTIVE ] ?? 0 ),
			'archived' => (int) ( $state[ Cohort::ARCHIVED ] ?? 0 ),
		);
	}

	public function kind_word( bool $programme ): string {
		$org = $this->org();
		$own = $org > 0 ? CohortWords::kind( $org, $programme ) : null;
		return $own ?? ( $programme ? __( 'Programme cohort', 'rooster-lms' ) : __( 'Course intake', 'rooster-lms' ) );
	}

	private function from(): SqlPart {
		global $wpdb;
		return SqlPart::of(
			'FROM %i c JOIN %i og ON og.id = c.org_id AND og.status NOT IN (%d, %d) WHERE 1 = 1',
			Db::table( 'cohorts' ),
			Db::table( 'orgs' ),
			OrgStatus::DELETED->value,
			OrgStatus::PENDING->value
		)->add( ScreenScope::unit_where( 'c.org_id', 'c.unit_id' ) );
	}

	private function facets(): array {
		if ( null !== $this->facets ) {
			return $this->facets;
		}
		global $wpdb;
		$this->facets = array(
			'state'  => array(),
			'course' => array(),
		);
		$org          = $this->ctx( 'org' );
		$where        = $org > 0 ? SqlPart::of( ' AND c.org_id = %d', $org ) : SqlPart::of( '' );
		foreach ( Db::rows( SqlPart::of( 'SELECT c.state, c.course_id, COUNT(*) AS n ' )->add( $this->from() )->add( $where )->add( ' GROUP BY c.state, c.course_id ORDER BY c.course_id' ) ) as $row ) {
			$state                           = (int) $row['state'];
			$this->facets['state'][ $state ] = ( $this->facets['state'][ $state ] ?? 0 ) + (int) $row['n'];
			$course                          = (int) $row['course_id'];
			if ( $course > 0 ) {
				$this->facets['course'][ $course ] = ( $this->facets['course'][ $course ] ?? 0 ) + (int) $row['n'];
			}
		}
		return $this->facets;
	}

	public function title( int $course ): string {
		if ( null === $this->titles ) {
			$courses      = array_keys( $this->facets()['course'] );
			$this->titles = array() === $courses ? array() : Services::posts()->titles( ObjectType::COURSE, $courses, Switcher::current() );
		}
		return (string) ( $this->titles[ $course ]['title'] ?? '#' . $course );
	}

	public function columns(): array {
		$org     = $this->org();
		$columns = array(
			new Column( 'name', ( $org > 0 ? CohortWords::singular( $org ) : null ) ?? __( 'Cohort', 'rooster-lms' ), true, 'start', false ),
			new Column( 'kind', __( 'Kind', 'rooster-lms' ) ),
			new Column( 'course', __( 'Course', 'rooster-lms' ) ),
		);
		if ( $this->many_orgs() ) {
			$columns[] = new Column( 'org', __( 'Organisation', 'rooster-lms' ) );
		}
		return array_merge(
			$columns,
			array(
				new Column( 'unit', __( 'Unit', 'rooster-lms' ) ),
				new Column( 'starts', __( 'Starts', 'rooster-lms' ), true ),
				new Column( 'ends', __( 'Ends', 'rooster-lms' ), true ),
				new Column( 'learners', __( 'Learners', 'rooster-lms' ), true, 'end' ),
				new Column( 'id', __( 'ID', 'rooster-lms' ), false, 'end', true, false ),
			)
		);
	}

	public function filters(): array {
		$filters = array();
		if ( $this->many_orgs() ) {
			$orgs = array( '' => __( 'Any organisation', 'rooster-lms' ) );
			foreach ( Pickers::org_options( false ) as $id => $name ) {
				$orgs[ (string) $id ] = $name;
			}
			$filters[] = new Filter( 'org', __( 'Organisation', 'rooster-lms' ), $orgs );
		}
		$filters[] = new Filter(
			'kind',
			__( 'Kind', 'rooster-lms' ),
			array(
				''              => __( 'Any kind', 'rooster-lms' ),
				'course_intake' => $this->kind_word( false ),
				'programme'     => $this->kind_word( true ),
			)
		);
		$courses   = array( '' => __( 'Any course', 'rooster-lms' ) );
		foreach ( array_keys( $this->facets()['course'] ) as $course ) {
			$courses[ (string) $course ] = $this->title( $course );
		}
		$filters[] = new Filter( 'course', __( 'Course', 'rooster-lms' ), $courses );
		$org       = $this->org() > 0 ? Services::org_repo()->get( $this->org() ) : null;
		if ( null !== $org ) {
			$units = array( '' => UnitLabels::units_phrase( $org, 'any', Names::display_language() ) );
			foreach ( Pickers::unit_options( $org, null, __( 'The organisation itself', 'rooster-lms' ) ) as $id => $label ) {
				$units[ (string) $id ] = $label;
			}
			if ( count( $units ) > 1 ) {
				$filters[] = new Filter( 'unit', __( 'Unit', 'rooster-lms' ), $units );
			}
		} elseif ( $this->many_orgs() ) {
			$filters[] = new Filter( 'unit', __( 'Unit', 'rooster-lms' ), array( '' => __( 'Any unit', 'rooster-lms' ) ), Filter::SELECT, 'org', __( 'Choose an organisation first', 'rooster-lms' ) );
		}
		return $filters;
	}

	public function search_label(): string {
		return __( 'Search cohorts', 'rooster-lms' );
	}

	public function default_order(): array {
		return array( 'starts', 'desc' );
	}

	public function kind(): string {
		return 'list';
	}

	public function caption(): string {
		$org = $this->org();
		if ( $org <= 0 ) {
			return __( 'Cohorts and programme cohorts', 'rooster-lms' );
		}
		return CohortWords::plural( $org ) ?? __( 'Cohorts', 'rooster-lms' );
	}

	public function empty_text( bool $filtered ): string {
		if ( $filtered ) {
			return parent::empty_text( true );
		}
		return $this->archived() ? __( 'No archived cohorts.', 'rooster-lms' ) : __( 'No active cohorts.', 'rooster-lms' );
	}

	public function table_class(): string {
		return 'rooster-lms-cohorts rooster-lms-cohorts-screen';
	}

	public function bulk(): array {
		return Bulk::standard( $this->archived() ? 'archived' : 'active' );
	}

	public function bulk_fields(): array {
		return Bulk::fields( self::BULK_ACTION );
	}

	public function can_view( int $user_id, array $context ): bool {
		return self::user_can( $user_id, AdminModule::ORGS_CAP );
	}

	public function page( TableQuery $q ): TablePage {
		global $wpdb;
		$from = $this->from()->add( SqlPart::of( ' AND c.state = %d', $this->archived() ? Cohort::ARCHIVED : Cohort::ACTIVE ) );
		$org  = (int) $q->filter( 'org' );
		$org  = $org > 0 ? $org : Pickers::only_org();
		if ( $org > 0 ) {
			$from = $from->add( SqlPart::of( ' AND c.org_id = %d', $org ) );
		}
		$kind = self::KINDS[ (string) $q->filter( 'kind' ) ] ?? null;
		if ( null !== $kind ) {
			$from = $from->add( SqlPart::of( ' AND c.kind = %d', $kind->value ) );
		}
		$course = (string) $q->filter( 'course' );
		if ( '' !== $course ) {
			$from = $from->add( SqlPart::of( ' AND c.course_id = %d', (int) $course ) );
		}
		$unit = (string) $q->filter( 'unit' );
		if ( '0' === $unit && $org > 0 ) {
			$from = $from->add( ' AND c.unit_id = 0' );
		} elseif ( '' !== $unit && $org > 0 ) {
			$from = $from->add( OrgUnitRepository::subtree_where( 'c.unit_id', array( (int) $unit ) ) );
		}
		if ( '' !== $q->search ) {
			$from = $from->add( $this->search_where( $q->search ) );
		}
		$dir   = 'desc' === $q->order ? 'DESC' : 'ASC';
		$order = match ( $q->orderby ) {
			'name' => 'c.name ' . $dir . ', c.id ' . $dir,
			'ends' => 'c.ends_at ' . $dir . ', c.id ' . $dir,
			'learners' => 'rl_learners ' . $dir . ', c.id ' . $dir,
			default => 'c.starts_at ' . $dir . ', c.id ' . $dir,
		};
		$select = SqlPart::of(
			'SELECT c.*, og.timezone AS rl_tz, CASE WHEN c.kind = %d THEN ( SELECT COUNT(*) FROM %i cm WHERE cm.cohort_id = c.id AND cm.left_at IS NULL ) ELSE ( SELECT COUNT(*) FROM %i g WHERE g.cohort_id = c.id AND g.revoked_at IS NULL ) END AS rl_learners, ',
			CohortKind::PROGRAMME->value,
			Db::table( 'cohort_members' ),
			Db::table( 'grants' )
		)->add( UnitPaths::select( 'c.unit_id' ) )->add( ' ' );
		$rows   = array();
		$chains = array();
		foreach ( Db::rows( $select->add( $from )->add( ' ORDER BY ' . $order )->add( SqlPart::of( ' LIMIT %d OFFSET %d', $q->per_page, $q->offset() ) ) ) as $row ) {
			$c                = Cohort::from_row( $row );
			$chains[ $c->id ] = isset( $row['rl_chain'] ) ? (string) $row['rl_chain'] : null;
			$rows[]           = array(
				'cohort'   => $c,
				'tz'       => (string) ( $row['rl_tz'] ?? '' ),
				'learners' => (int) $row['rl_learners'],
			);
		}
		$this->paths = array() === $chains ? array() : UnitPaths::labels( $chains, Names::display_language() );
		$views       = $this->view_counts();
		$total       = $q->filtered()
			? $this->counted( $q, count( $rows ), static fn(): int => (int) Db::value( SqlPart::of( 'SELECT COUNT(*) ' )->add( $from ) ) )
			: ( $this->archived() ? $views['archived'] : $views['active'] );
		return new TablePage( $rows, $total );
	}

	private function search_where( string $search ): SqlPart {
		global $wpdb;
		$needle  = Fold::fold( $search );
		$courses = array_values( array_filter( array_keys( $this->facets()['course'] ), fn( int $id ): bool => str_contains( Fold::fold( $this->title( $id ) ), $needle ) ) );
		$or      = array( SqlPart::of( 'c.name LIKE %s', '%' . $wpdb->esc_like( $search ) . '%' ) );
		if ( array() !== $courses ) {
			$or[] = SqlPart::of( 'c.course_id IN (' . implode( ',', array_fill( 0, count( $courses ), '%d' ) ) . ')', $courses );
		}
		return SqlPart::of( ' AND ( ' )->add( SqlPart::join( ' OR ', $or ) )->add( ' )' );
	}

	private function zone( string $name ): \DateTimeZone {
		if ( ! isset( $this->zones[ $name ] ) ) {
			try {
				$this->zones[ $name ] = '' === $name ? wp_timezone() : new \DateTimeZone( $name );
			} catch ( \Exception $e ) {
				$this->zones[ $name ] = wp_timezone();
			}
		}
		return $this->zones[ $name ];
	}

	public static function actions( Cohort $c ): array {
		$items  = array(
			RowActions::edit(
				AdminModule::page_url(
					AdminModule::COHORTS_SLUG,
					array(
						'action' => 'edit',
						'id'     => $c->id,
					)
				)
			),
			RowActions::link( __( 'Learners', 'rooster-lms' ), OrgAssessments::tab_url( $c->org_id, array( 'cohort' => $c->id ) ), false, 'learners' ),
			$c->is_active() ? RowActions::archive( 'rooster_lms_cohort_archive', $c->id ) : RowActions::restore( 'rooster_lms_cohort_restore', $c->id ),
			RowActions::delete( 'rooster_lms_cohort_delete', $c->id, $c->name ),
		);
		$invite = OrgAssessments::invite_url( $c );
		if ( '' !== $invite ) {
			$items[] = RowActions::link( __( 'Invite to join', 'rooster-lms' ), $invite, false, 'invite' );
		}
		return $items;
	}

	public function row( mixed $row ): string {
		if ( ! is_array( $row ) || ! ( $row['cohort'] ?? null ) instanceof Cohort ) {
			return '';
		}
		$c        = $row['cohort'];
		$zone     = $this->zone( (string) $row['tz'] );
		$unit     = (string) ( $this->paths[ $c->id ] ?? '' );
		$org_cell = '';
		if ( $this->many_orgs() ) {
			$org_name = Pickers::org_options( false )[ $c->org_id ] ?? '#' . $c->org_id;
			$org_cell = '<td><a href="' . esc_url( OrgAssessments::tab_url( $c->org_id ) ) . '">' . esc_html( $org_name ) . '</a></td>';
		}
		return sprintf(
			'<tr data-cohort="%1$d" data-org="%2$d" data-kind="%3$s">%4$s<td><strong><a class="row-title" href="%5$s">%6$s</a></strong>%7$s</td><td>%8$s</td><td>%9$s</td>%10$s<td>%11$s</td><td>%12$s</td><td>%13$s</td><td>%14$s</td><td>%1$d</td></tr>',
			$c->id,
			$c->org_id,
			esc_attr( $c->kind()->slug() ),
			/* translators: %s: the name of a cohort. */
			DataTable::check_cell( $c->id, sprintf( __( 'Select %s', 'rooster-lms' ), $c->name ) ),
			esc_url(
				AdminModule::page_url(
					AdminModule::COHORTS_SLUG,
					array(
						'action' => 'edit',
						'id'     => $c->id,
					)
				)
			),
			esc_html( $c->name ),
			RowActions::html( self::actions( $c ) ),
			esc_html( $this->kind_word( $c->is_programme() ) ),
			esc_html( $c->is_programme() ? '—' : $this->title( $c->course_id ) ),
			$org_cell,
			esc_html( '' !== $unit ? $unit : '—' ),
			esc_html( PolicyForm::local_text( $c->starts_at, $zone ) ),
			esc_html( PolicyForm::local_text( $c->ends_at, $zone ) ),
			esc_html( number_format_i18n( (int) $row['learners'] ) )
		);
	}
}

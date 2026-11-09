<?php

namespace RoosterLMS\Admin\Tables;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\Bulk;
use RoosterLMS\Admin\OrgOfferings;
use RoosterLMS\Admin\PolicyForm;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Fold;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Orgs\Cohort;
use RoosterLMS\Orgs\Offering;
use RoosterLMS\Orgs\OfferingEnrolment;
use RoosterLMS\Orgs\OrgUnit;
use RoosterLMS\Orgs\OrgUnitRepository;
use RoosterLMS\Orgs\UnitLabels;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Filter;
use RoosterLMS\UI\TablePage;
use RoosterLMS\UI\TableQuery;

defined( 'ABSPATH' ) || exit;

final class OrgOfferingsTable extends AdminTable {

	public const ID = 'admin.org-offerings';

	public const STATES = array(
		'open'     => Offering::OPEN,
		'closed'   => Offering::CLOSED,
		'archived' => Offering::ARCHIVED,
	);

	public const VIEW_ARG = 'offering_status';

	public const BULK_ACTION = 'rooster_lms_offerings_bulk';

	private ?array $facets = null;

	private ?array $cohorts = null;

	private ?array $titles = null;

	private ?array $units = null;

	private array $paths = array();

	private ?\DateTimeZone $zone = null;

	public function __construct( int $org = 0 ) {
		if ( $org > 0 ) {
			$this->context = array( 'org' => $org );
		}
	}

	public function id(): string {
		return self::ID;
	}

	protected function slug(): string {
		return AdminModule::ORGS_SLUG;
	}

	protected function page_args(): array {
		$view = array_search( $this->view(), self::STATES, true );
		return array(
			'action' => 'edit',
			'org'    => $this->ctx( 'org' ),
			'tab'    => OrgOfferings::TAB,
		) + ( false === $view ? array() : array( self::VIEW_ARG => (string) $view ) );
	}

	public function view(): int {
		$view = $this->ctx( 'view' );
		return in_array( $view, self::STATES, true ) ? $view : 0;
	}

	public function view_counts(): array {
		$state = $this->facets()['state'];
		$open  = (int) ( $state[ Offering::OPEN ] ?? 0 );
		$shut  = (int) ( $state[ Offering::CLOSED ] ?? 0 );
		return array(
			'all'      => $open + $shut,
			'open'     => $open,
			'closed'   => $shut,
			'archived' => (int) ( $state[ Offering::ARCHIVED ] ?? 0 ),
		);
	}

	private function facets(): array {
		if ( null !== $this->facets ) {
			return $this->facets;
		}
		$this->facets = array(
			'catalogue' => array(),
			'course'    => array(),
			'cohort'    => array(),
			'unit'      => array(),
			'state'     => array(),
			'all'       => 0,
		);
		$org          = $this->ctx( 'org' );
		if ( $org <= 0 ) {
			return $this->facets;
		}
		$rows = Db::rows(

				'( SELECT 0 AS k, oc.course_id, 0 AS cohort_id, 0 AS unit_id, 0 AS state, 0 AS n, oc.added_at FROM %i oc JOIN %i c ON c.id = oc.course_id AND c.state <> %d WHERE oc.org_id = %d ) UNION ALL ( SELECT 1 AS k, course_id, cohort_id, unit_id, state, COUNT(*) AS n, NULL AS added_at FROM %i WHERE org_id = %d GROUP BY course_id, cohort_id, unit_id, state ) ORDER BY k, added_at, course_id',
				Db::table( 'org_catalogue' ),
				Db::table( 'courses' ),
				\RoosterLMS\Content\ObjectState::ARCHIVED->value,
				$org,
				Db::table( 'offerings' ),
				$org

		);
		foreach ( $rows as $row ) {
			if ( 0 === (int) $row['k'] ) {
				$this->facets['catalogue'][] = (int) $row['course_id'];
				continue;
			}
			$n                    = (int) $row['n'];
			$this->facets['all'] += $n;
			$state                = (int) $row['state'];
			$this->facets['state'][ $state ] = ( $this->facets['state'][ $state ] ?? 0 ) + $n;
			foreach ( array( 'course', 'cohort', 'unit' ) as $key ) {
				$value                          = (int) $row[ $key . '_id' ];
				$this->facets[ $key ][ $value ] = ( $this->facets[ $key ][ $value ] ?? 0 ) + $n;
			}
		}
		return $this->facets;
	}

	public function catalogue(): array {
		return $this->facets()['catalogue'];
	}

	public function is_empty(): bool {
		return 0 === $this->facets()['all'];
	}

	public function cohorts(): array {
		if ( null === $this->cohorts ) {
			$this->cohorts = array();
			foreach ( Services::cohort_repo()->for_org( $this->ctx( 'org' ), 0, true, 0, 0, null, 0 ) as $c ) {
				$this->cohorts[ $c->id ] = $c;
			}
		}
		return $this->cohorts;
	}

	public function title( int $course ): string {
		if ( null === $this->titles ) {
			$facets       = $this->facets();
			$courses      = array_values( array_unique( array_merge( $facets['catalogue'], array_keys( $facets['course'] ), array_map( static fn( Cohort $c ): int => $c->course_id, $this->cohorts() ) ) ) );
			$this->titles = array() === $courses ? array() : Services::posts()->titles( ObjectType::COURSE, $courses, Switcher::current() );
		}
		return (string) ( $this->titles[ $course ]['title'] ?? '#' . $course );
	}

	public function units(): array {
		if ( null === $this->units ) {
			$this->units = array_values( array_filter( Services::org_unit_repo()->for_org( $this->ctx( 'org' ), true ), static fn( OrgUnit $u ): bool => ! $u->is_root() ) );
			$this->paths = array() === $this->units ? array() : Services::org_unit_repo()->path_labels( array_map( static fn( OrgUnit $u ): int => $u->id, $this->units ), Switcher::current() );
		}
		return $this->units;
	}

	public function paths(): array {
		$this->units();
		return $this->paths;
	}

	public function level(): string {
		return UnitLabels::member_column( $this->ctx( 'org' ), Switcher::current() )[0];
	}

	public function columns(): array {
		$level = $this->level();
		return array(
			new Column( 'name', __( 'Offering', 'rooster-lms' ), true, 'start', false ),
			new Column( 'cohort', __( 'Cohort', 'rooster-lms' ) ),
			new Column( 'unit', '' !== $level ? $level : __( 'Part of the organisation', 'rooster-lms' ) ),
			new Column( 'starts', __( 'Starts', 'rooster-lms' ), true ),
			new Column( 'ends', __( 'Ends', 'rooster-lms' ), true ),
			new Column( 'learners', __( 'Learners', 'rooster-lms' ), true, 'end' ),
			new Column( 'state', __( 'State', 'rooster-lms' ) ),
		);
	}

	public function bulk(): array {
		return Bulk::standard( Offering::ARCHIVED === $this->view() ? 'archived' : 'active' );
	}

	public function bulk_fields(): array {
		return Bulk::fields( self::BULK_ACTION );
	}

	public function filters(): array {
		$facets  = $this->facets();
		$cohorts = $this->cohorts();
		$courses = array( '' => __( 'Any course', 'rooster-lms' ) );
		foreach ( array_keys( $facets['course'] ) as $course ) {
			$courses[ (string) $course ] = $this->title( $course );
		}
		$by_cohort = array( '' => __( 'Any cohort', 'rooster-lms' ) );
		foreach ( array_keys( $facets['cohort'] ) as $cohort ) {
			$by_cohort[ (string) $cohort ] = 0 === $cohort ? __( 'No cohort', 'rooster-lms' ) : ( isset( $cohorts[ $cohort ] ) ? $cohorts[ $cohort ]->name : '#' . $cohort );
		}
		$filters = array(
			new Filter( 'course', __( 'Course', 'rooster-lms' ), $courses ),
			new Filter( 'cohort', __( 'Cohort', 'rooster-lms' ), $by_cohort ),
		);
		$level   = $this->level();
		if ( '' !== $level ) {
			$paths = $this->paths();
			$units = array( '' => UnitLabels::units_phrase( $this->ctx( 'org' ), 'any', Switcher::current() ) );
			foreach ( array_keys( $facets['unit'] ) as $unit ) {
				$units[ (string) $unit ] = 0 === $unit ? __( 'The organisation itself', 'rooster-lms' ) : (string) ( $paths[ $unit ] ?? '#' . $unit );
			}
			$filters[] = new Filter( 'unit', $level, $units );
		}
		return $filters;
	}

	public function local_filters(): array {
		$out = array(
			'course' => array(),
			'cohort' => array(),
		);
		if ( '' !== $this->level() ) {
			$out['unit'] = array();
		}
		return $out;
	}

	public function filter_values( mixed $row ): array {
		if ( ! is_array( $row ) || ! ( $row['offering'] ?? null ) instanceof Offering ) {
			return array();
		}
		$o   = $row['offering'];
		$out = array(
			'course' => array( (string) $o->course_id ),
			'cohort' => array( (string) $o->cohort_id ),
		);
		if ( '' !== $this->level() ) {
			$this->units();
			$out['unit'] = 0 === $o->unit_id ? array( '0' ) : array_map( 'strval', Services::org_unit_repo()->ancestor_ids( $o->unit_id ) );
		}
		return $out;
	}

	public function local_sorts(): array {
		$date = array(
			'type' => 'date',
			'tie'  => 'dir',
		);
		return array(
			'name'     => array(
				'type' => 'text',
				'tie'  => 'dir',
			),
			'starts'   => $date,
			'ends'     => $date,
			'learners' => array(
				'type' => 'number',
				'tie'  => 'dir',
			),
		);
	}

	public function sort_values( mixed $row ): array {
		if ( ! is_array( $row ) || ! ( $row['offering'] ?? null ) instanceof Offering ) {
			return array();
		}
		$o = $row['offering'];
		return array(
			'_id'      => $o->id,
			'name'     => '' !== $o->name ? $o->name : Fold::fold( $this->title( $o->course_id ) ),
			'starts'   => $o->starts_at,
			'ends'     => $o->ends_at,
			'learners' => (int) $row['active'],
		);
	}

	public function search_label(): string {
		return __( 'Search offerings', 'rooster-lms' );
	}

	public function kind(): string {
		return 'list';
	}

	public function caption(): string {
		return __( 'Offerings', 'rooster-lms' );
	}

	public function empty_text( bool $filtered ): string {
		if ( $filtered ) {
			return parent::empty_text( true );
		}
		return match ( $this->view() ) {
			Offering::OPEN => __( 'No open offerings.', 'rooster-lms' ),
			Offering::CLOSED => __( 'No closed offerings.', 'rooster-lms' ),
			Offering::ARCHIVED => __( 'No archived offerings.', 'rooster-lms' ),
			default => __( 'No open or closed offerings.', 'rooster-lms' ),
		};
	}

	public function table_class(): string {
		return 'rooster-lms-offerings';
	}

	public function can_view( int $user_id, array $context ): bool {
		return (int) ( $context['org'] ?? 0 ) > 0 && self::user_can( $user_id, AdminModule::ORGS_CAP );
	}

	public function page( TableQuery $q ): TablePage {
		if ( $this->is_empty() ) {
			return new TablePage( array(), 0 );
		}
		global $wpdb;
		$from  = SqlPart::of( 'FROM %i o WHERE o.org_id = %d', Db::table( 'offerings' ), $this->ctx( 'org' ) );
		$state = $this->view();
		$from = $from->add( $state > 0 ? SqlPart::of( ' AND o.state = %d', $state ) : SqlPart::of( ' AND o.state <> %d', Offering::ARCHIVED ) );
		foreach ( array( 'course', 'cohort' ) as $key ) {
			$value = (string) $q->filter( $key );
			if ( '' !== $value ) {
				$from = $from->add( SqlPart::of( ' AND %i.%i = %d', 'o', $key . '_id', (int) $value ) );
			}
		}
		$unit = (string) $q->filter( 'unit' );
		if ( '0' === $unit ) {
			$from = $from->add( ' AND o.unit_id = 0' );
		} elseif ( '' !== $unit ) {
			$from = $from->add( OrgUnitRepository::subtree_where( 'o.unit_id', array( (int) $unit ) ) );
		}
		if ( '' !== $q->search ) {
			$from = $from->add( $this->search_where( $q->search ) );
		}
		$dir   = 'desc' === $q->order ? 'DESC' : 'ASC';
		$name  = 'name' === $q->orderby ? $this->name_order() : SqlPart::of( '' );
		$order = match ( $q->orderby ) {
			'name' => SqlPart::of( '( ' )->add( $name )->add( " ) = '', " )->add( $name )->add( ' ' . $dir . ', o.id ' . $dir ),
			'starts' => SqlPart::of( 'o.starts_at ' . $dir . ', o.id ' . $dir ),
			'ends' => SqlPart::of( 'o.ends_at ' . $dir . ', o.id ' . $dir ),
			'learners' => SqlPart::of( 'n_active ' . $dir . ', o.id ' . $dir ),
			default => SqlPart::of( 'o.id DESC' ),
		};
		$select = SqlPart::of( 'SELECT o.*, ( SELECT COUNT(*) FROM %i ca WHERE ca.offering_id = o.id AND ca.status = %d ) AS n_active, ( SELECT COUNT(*) FROM %i cw WHERE cw.offering_id = o.id AND cw.status = %d ) AS n_withdrawn ', Db::table( 'offering_enrolments' ), OfferingEnrolment::ACTIVE, Db::table( 'offering_enrolments' ), OfferingEnrolment::WITHDRAWN );
		$rows = array();
		foreach ( Db::rows( $select->add( $from )->add( ' ORDER BY ' )->add( $order )->add( SqlPart::of( ' LIMIT %d OFFSET %d', $q->per_page, $q->offset() ) ) ) as $row ) {
			$rows[] = array(
				'offering' => Offering::from_row( $row ),
				'active'   => (int) $row['n_active'],
			);
		}
		$views = $this->view_counts();
		$total = $q->filtered() ? $this->counted( $q, count( $rows ), static fn(): int => (int) Db::value( SqlPart::of( 'SELECT COUNT(*) ' )->add( $from ) ) ) : match ( $state ) {
			Offering::OPEN => $views['open'],
			Offering::CLOSED => $views['closed'],
			Offering::ARCHIVED => $views['archived'],
			default => $views['all'],
		};
		return new TablePage( $rows, $total );
	}

	private function search_where( string $search ): SqlPart {
		global $wpdb;
		$needle  = Fold::fold( $search );
		$facets  = $this->facets();
		$cohorts = $this->cohorts();
		$paths   = $this->paths();
		$or      = array( SqlPart::of( 'o.name LIKE %s', '%' . $wpdb->esc_like( $search ) . '%' ) );
		$match   = array(
			'course_id' => array_filter( array_keys( $facets['course'] ), fn( int $id ): bool => str_contains( Fold::fold( $this->title( $id ) ), $needle ) ),
			'cohort_id' => array_filter( array_keys( $facets['cohort'] ), static fn( int $id ): bool => isset( $cohorts[ $id ] ) && str_contains( Fold::fold( $cohorts[ $id ]->name ), $needle ) ),
			'unit_id'   => array_filter( array_keys( $facets['unit'] ), static fn( int $id ): bool => isset( $paths[ $id ] ) && str_contains( Fold::fold( $paths[ $id ] ), $needle ) ),
		);
		foreach ( $match as $column => $ids ) {
			if ( array() !== $ids ) {
				$or[] = SqlPart::of( 'o.%i IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( $column ), array_map( 'intval', $ids ) ) );
			}
		}
		return SqlPart::of( ' AND ( ' )->add( SqlPart::join( ' OR ', $or ) )->add( ' )' );
	}

	private function name_order(): SqlPart {
		global $wpdb;
		$cases = SqlPart::of( '' );
		foreach ( array_keys( $this->facets()['course'] ) as $course ) {
			$cases = $cases->add( SqlPart::of( ' WHEN %d THEN %s', $course, Fold::fold( $this->title( $course ) ) ) );
		}
		return $cases->is_empty() ? SqlPart::of( 'o.name' ) : SqlPart::of( "COALESCE( NULLIF( o.name, '' ), CASE o.course_id" )->add( $cases )->add( ' END )' );
	}

	public function row( mixed $row ): string {
		if ( ! is_array( $row ) || ! ( $row['offering'] ?? null ) instanceof Offering ) {
			return '';
		}
		$o            = $row['offering'];
		$this->zone ??= PolicyForm::org_zone( Services::org_repo()->get( $this->ctx( 'org' ) ) );
		$cohorts      = $this->cohorts();
		$paths        = $this->paths();
		$name         = '' !== $o->name ? $o->name : $this->title( $o->course_id );
		$cohort       = isset( $cohorts[ $o->cohort_id ] ) ? $cohorts[ $o->cohort_id ]->name : '';
		$unit         = (string) ( $paths[ $o->unit_id ] ?? '' );
		return sprintf(
			'<tr data-offering="%1$d" data-state="%12$s">%13$s<td><a href="%2$s">%3$s</a><br /><span class="rooster-lms-muted">%4$s</span>%11$s</td><td>%5$s</td><td>%6$s</td><td>%7$s</td><td>%8$s</td><td>%9$s</td><td>%10$s</td></tr>',
			$o->id,
			esc_url( OrgOfferings::url( $o->org_id, array( 'offering' => $o->id ) ) ),
			esc_html( $name ),
			esc_html( $this->title( $o->course_id ) ),
			esc_html( '' !== $cohort ? $cohort : '—' ),
			esc_html( '' !== $unit ? $unit : '—' ),
			esc_html( PolicyForm::local_text( $o->starts_at, $this->zone ) ),
			esc_html( PolicyForm::local_text( $o->ends_at, $this->zone ) ),
			esc_html( number_format_i18n( (int) $row['active'] ) ),
			OrgOfferings::state_badge( $o->state ),
			OrgOfferings::row_actions( $o, $name ),
			esc_attr( (string) array_search( $o->state, self::STATES, true ) ),
			/* translators: %s: the name of an offering. */
			DataTable::check_cell( $o->id, sprintf( __( 'Select %s', 'rooster-lms' ), $name ) )
		);
	}
}

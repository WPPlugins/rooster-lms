<?php

namespace RoosterLMS\Admin\Tables;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\Bulk;
use RoosterLMS\Admin\OrgOfferings;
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
use RoosterLMS\Orgs\Offering;
use RoosterLMS\Orgs\OfferingEnrolment;
use RoosterLMS\Orgs\OrgStatus;
use RoosterLMS\Orgs\OrgUnitRepository;
use RoosterLMS\Orgs\UnitLabels;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Filter;
use RoosterLMS\UI\TablePage;
use RoosterLMS\UI\TableQuery;

defined( 'ABSPATH' ) || exit;

final class OfferingsTable extends AdminTable {

	public const ID = 'admin.offerings';

	public const VIEW_ARG = 'status';

	private ?array $facets = null;

	private ?array $titles = null;

	private array $paths = array();

	private array $zones = array();

	public function id(): string {
		return self::ID;
	}

	protected function slug(): string {
		return AdminModule::OFFERINGS_SLUG;
	}

	protected function page_args(): array {
		$view = array_search( $this->view(), OrgOfferingsTable::STATES, true );
		return false === $view ? array() : array( self::VIEW_ARG => (string) $view );
	}

	public function mode(): string {
		return 'none';
	}

	public function search_live(): bool {
		return true;
	}

	public function view(): int {
		$view = $this->ctx( 'view' );
		return in_array( $view, OrgOfferingsTable::STATES, true ) ? $view : 0;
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
		$open  = (int) ( $state[ Offering::OPEN ] ?? 0 );
		$shut  = (int) ( $state[ Offering::CLOSED ] ?? 0 );
		return array(
			'all'      => $open + $shut,
			'open'     => $open,
			'closed'   => $shut,
			'archived' => (int) ( $state[ Offering::ARCHIVED ] ?? 0 ),
		);
	}

	private function from(): SqlPart {
		global $wpdb;
		return SqlPart::of(
			'FROM %i o JOIN %i og ON og.id = o.org_id AND og.status NOT IN (%d, %d) LEFT JOIN %i c ON c.id = o.cohort_id WHERE 1 = 1',
			Db::table( 'offerings' ),
			Db::table( 'orgs' ),
			OrgStatus::DELETED->value,
			OrgStatus::PENDING->value,
			Db::table( 'cohorts' )
		)->add( ScreenScope::unit_where( 'o.org_id', 'o.unit_id' ) );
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
		$where        = $org > 0 ? SqlPart::of( ' AND o.org_id = %d', $org ) : SqlPart::of( '' );
		foreach ( Db::rows( SqlPart::of( 'SELECT o.state, o.course_id, COUNT(*) AS n ' )->add( $this->from() )->add( $where )->add( ' GROUP BY o.state, o.course_id ORDER BY o.course_id' ) ) as $row ) {
			$state                             = (int) $row['state'];
			$course                            = (int) $row['course_id'];
			$this->facets['state'][ $state ]   = ( $this->facets['state'][ $state ] ?? 0 ) + (int) $row['n'];
			$this->facets['course'][ $course ] = ( $this->facets['course'][ $course ] ?? 0 ) + (int) $row['n'];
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
		$columns = array(
			new Column( 'name', __( 'Offering', 'rooster-lms' ), true, 'start', false ),
			new Column( 'course', __( 'Course', 'rooster-lms' ) ),
		);
		if ( $this->many_orgs() ) {
			$columns[] = new Column( 'org', __( 'Organisation', 'rooster-lms' ) );
		}
		return array_merge(
			$columns,
			array(
				new Column( 'cohort', __( 'Cohort', 'rooster-lms' ) ),
				new Column( 'unit', __( 'Unit', 'rooster-lms' ) ),
				new Column( 'starts', __( 'Starts', 'rooster-lms' ), true ),
				new Column( 'ends', __( 'Ends', 'rooster-lms' ), true ),
				new Column( 'learners', __( 'Learners', 'rooster-lms' ), true, 'end' ),
				new Column( 'state', __( 'State', 'rooster-lms' ) ),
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
		$courses = array( '' => __( 'Any course', 'rooster-lms' ) );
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
			$cohorts = array(
				''  => __( 'Any cohort', 'rooster-lms' ),
				'0' => __( 'No cohort', 'rooster-lms' ),
			);
			foreach ( Services::cohort_repo()->for_org( $org->id, 0, true, 0, 0, null, 0 ) as $c ) {
				$cohorts[ (string) $c->id ] = $c->name;
			}
			$filters[] = new Filter( 'cohort', __( 'Cohort', 'rooster-lms' ), $cohorts );
		}
		return $filters;
	}

	public function search_label(): string {
		return __( 'Search offerings', 'rooster-lms' );
	}

	public function default_order(): array {
		return array( 'starts', 'desc' );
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
		return 'rooster-lms-offerings rooster-lms-offerings-screen';
	}

	public function bulk(): array {
		return Bulk::standard( Offering::ARCHIVED === $this->view() ? 'archived' : 'active' );
	}

	public function bulk_fields(): array {
		return Bulk::fields( OrgOfferingsTable::BULK_ACTION );
	}

	public function can_view( int $user_id, array $context ): bool {
		return self::user_can( $user_id, AdminModule::ORGS_CAP );
	}

	public function page( TableQuery $q ): TablePage {
		global $wpdb;
		$from  = $this->from();
		$state = $this->view();
		$from = $from->add( $state > 0 ? SqlPart::of( ' AND o.state = %d', $state ) : SqlPart::of( ' AND o.state <> %d', Offering::ARCHIVED ) );
		$org   = (int) $q->filter( 'org' );
		$org   = $org > 0 ? $org : Pickers::only_org();
		if ( $org > 0 ) {
			$from = $from->add( SqlPart::of( ' AND o.org_id = %d', $org ) );
		}
		$course = (string) $q->filter( 'course' );
		if ( '' !== $course ) {
			$from = $from->add( SqlPart::of( ' AND o.course_id = %d', (int) $course ) );
		}
		$cohort = (string) $q->filter( 'cohort' );
		if ( '' !== $cohort && $org > 0 ) {
			$from = $from->add( SqlPart::of( ' AND o.cohort_id = %d', (int) $cohort ) );
		}
		$unit = (string) $q->filter( 'unit' );
		if ( '0' === $unit && $org > 0 ) {
			$from = $from->add( ' AND o.unit_id = 0' );
		} elseif ( '' !== $unit && $org > 0 ) {
			$from = $from->add( OrgUnitRepository::subtree_where( 'o.unit_id', array( (int) $unit ) ) );
		}
		if ( '' !== $q->search ) {
			$from = $from->add( $this->search_where( $q->search ) );
		}
		$dir   = 'desc' === $q->order ? 'DESC' : 'ASC';
		$order = match ( $q->orderby ) {
			'name' => $this->name_order()->add( ' ' . $dir . ', o.id ' . $dir ),
			'ends' => SqlPart::of( 'o.ends_at ' . $dir . ', o.id ' . $dir ),
			'learners' => SqlPart::of( 'rl_active ' . $dir . ', o.id ' . $dir ),
			default => SqlPart::of( 'o.starts_at ' . $dir . ', o.id ' . $dir ),
		};
		$select = SqlPart::of( 'SELECT o.*, c.name AS rl_cohort, og.timezone AS rl_tz, ( SELECT COUNT(*) FROM %i ca WHERE ca.offering_id = o.id AND ca.status = %d ) AS rl_active, ', Db::table( 'offering_enrolments' ), OfferingEnrolment::ACTIVE )->add( UnitPaths::select( 'o.unit_id' ) )->add( ' ' );
		$rows   = array();
		$chains = array();
		foreach ( Db::rows( $select->add( $from )->add( ' ORDER BY ' )->add( $order )->add( SqlPart::of( ' LIMIT %d OFFSET %d', $q->per_page, $q->offset() ) ) ) as $row ) {
			$o                = Offering::from_row( $row );
			$chains[ $o->id ] = isset( $row['rl_chain'] ) ? (string) $row['rl_chain'] : null;
			$rows[]           = array(
				'offering' => $o,
				'cohort'   => (string) ( $row['rl_cohort'] ?? '' ),
				'tz'       => (string) ( $row['rl_tz'] ?? '' ),
				'active'   => (int) $row['rl_active'],
			);
		}
		$this->paths = array() === $chains ? array() : UnitPaths::labels( $chains, Names::display_language() );
		$views       = $this->view_counts();
		$total       = $q->filtered()
			? $this->counted( $q, count( $rows ), static fn(): int => (int) Db::value( SqlPart::of( 'SELECT COUNT(*) ' )->add( $from ) ) )
			: match ( $state ) {
				Offering::OPEN => $views['open'],
				Offering::CLOSED => $views['closed'],
				Offering::ARCHIVED => $views['archived'],
				default => $views['all'],
			};
		return new TablePage( $rows, $total );
	}

	private function search_where( string $search ): SqlPart {
		global $wpdb;
		$like    = '%' . $wpdb->esc_like( $search ) . '%';
		$needle  = Fold::fold( $search );
		$courses = array_values( array_filter( array_keys( $this->facets()['course'] ), fn( int $id ): bool => str_contains( Fold::fold( $this->title( $id ) ), $needle ) ) );
		$or      = array( SqlPart::of( 'o.name LIKE %s OR c.name LIKE %s', $like, $like ) );
		if ( array() !== $courses ) {
			$or[] = SqlPart::of( 'o.course_id IN (' . implode( ',', array_fill( 0, count( $courses ), '%d' ) ) . ')', $courses );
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

	public function row( mixed $row ): string {
		if ( ! is_array( $row ) || ! ( $row['offering'] ?? null ) instanceof Offering ) {
			return '';
		}
		$o        = $row['offering'];
		$zone     = $this->zone( (string) $row['tz'] );
		$course   = $this->title( $o->course_id );
		$name     = '' !== $o->name ? $o->name : $course;
		$page     = OrgOfferings::url( $o->org_id, array( 'offering' => $o->id ) );
		$edit     = AdminModule::page_url(
			AdminModule::OFFERINGS_SLUG,
			array(
				'action' => 'edit',
				'id'     => $o->id,
			)
		);
		$unit     = (string) ( $this->paths[ $o->id ] ?? '' );
		$cohort   = (string) $row['cohort'];
		$actions  = array_merge(
			array(
				RowActions::edit( $edit ),
				RowActions::link( __( 'Learners', 'rooster-lms' ), $page, false, 'learners' ),
			),
			OrgOfferings::row_items( $o, $name )
		);
		$org_cell = '';
		if ( $this->many_orgs() ) {
			$org_name = Pickers::org_options( false )[ $o->org_id ] ?? '#' . $o->org_id;
			$org_cell = '<td><a href="' . esc_url( OrgOfferings::url( $o->org_id ) ) . '">' . esc_html( $org_name ) . '</a></td>';
		}
		return sprintf(
			'<tr data-offering="%1$d" data-org="%2$d" data-state="%3$s">%4$s<td><strong><a class="row-title" href="%5$s">%6$s</a></strong>%7$s</td><td>%8$s</td>%9$s<td>%10$s</td><td>%11$s</td><td>%12$s</td><td>%13$s</td><td>%14$s</td><td>%15$s</td><td>%1$d</td></tr>',
			$o->id,
			$o->org_id,
			esc_attr( $o->state_slug() ),
			/* translators: %s: the name of an offering. */
			DataTable::check_cell( $o->id, sprintf( __( 'Select %s', 'rooster-lms' ), $name ) ),
			esc_url( $edit ),
			esc_html( $name ),
			RowActions::html( $actions ),
			esc_html( $course ),
			$org_cell,
			esc_html( '' !== $cohort ? $cohort : '—' ),
			esc_html( '' !== $unit ? $unit : '—' ),
			esc_html( PolicyForm::local_text( $o->starts_at, $zone ) ),
			esc_html( PolicyForm::local_text( $o->ends_at, $zone ) ),
			esc_html( number_format_i18n( (int) $row['active'] ) ),
			OrgOfferings::state_badge( $o->state )
		);
	}
}

<?php

namespace RoosterLMS\Admin\Tables;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\OrgHandlers;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Core\Clock;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\Enrolment\Grant;
use RoosterLMS\I18n\Fold;
use RoosterLMS\I18n\Format;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\I18n\Names;
use RoosterLMS\Orgs\MemberRole;
use RoosterLMS\Orgs\MemberRow;
use RoosterLMS\Orgs\MemberStatus;
use RoosterLMS\Orgs\Membership;
use RoosterLMS\Orgs\OrgScope;
use RoosterLMS\Orgs\OrgUnitRepository;
use RoosterLMS\Orgs\StaffStatus;
use RoosterLMS\Orgs\UnitLabels;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\Filter;
use RoosterLMS\UI\TablePage;
use RoosterLMS\UI\TableQuery;

defined( 'ABSPATH' ) || exit;

final class OrgMembersTable extends AdminTable {

	public const ID = 'admin.org-members';

	public const PER_PAGE = 50;

	public const CATALOGUE_LIMIT = 500;

	private ?array $facets = null;

	private ?array $names = null;

	private array $items = array();

	private ?OrgScope $editor = null;

	private array $assigned = array();

	private array $grants = array();

	private array $titles = array();

	private ?array $field_defs = null;

	private string $today = '';

	private array $sort_roles = array();

	private array $sort_units = array();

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
		return array(
			'action' => 'edit',
			'org'    => $this->ctx( 'org' ),
			'tab'    => 'members',
		);
	}

	public function columns(): array {
		$out = array(
			new Column( 'name', __( 'Name', 'rooster-lms' ), true, 'start', false ),
			new Column( 'email', __( 'E-mail', 'rooster-lms' ), true ),
			new Column( 'job_role', __( 'Job role', 'rooster-lms' ), true ),
			new Column( 'location', $this->unit_labels()[0], true ),
			new Column( 'staff_status', __( 'Status', 'rooster-lms' ), true ),
			new Column( 'active_until', __( 'Active until', 'rooster-lms' ), true, 'start', true, false ),
		);
		foreach ( $this->field_defs() as $def ) {
			$out[] = new Column( $def->sheet_key(), $def->shown(), in_array( $def->kind, array( 'text', 'number', 'date' ), true ), 'start', true, false );
		}
		$out[] = new Column( 'roles', __( 'Roles', 'rooster-lms' ) );
		$out[] = new Column( 'courses', __( 'Courses', 'rooster-lms' ) );
		$out[] = new Column( 'remove', __( 'Membership', 'rooster-lms' ) );
		return $out;
	}

	private function field_defs(): array {
		if ( null === $this->field_defs ) {
			$this->field_defs = array();
			$org              = \RoosterLMS\Orgs\Registration\FieldValues::ready() && $this->ctx( 'org' ) > 0 ? Services::org_repo()->get( $this->ctx( 'org' ) ) : null;
			if ( null !== $org && \RoosterLMS\Orgs\Registration\FieldSet::for_settings( $org->settings )->has_fields() ) {
				foreach ( \RoosterLMS\Orgs\Registration\FieldSet::of( $org, Names::display_language() )->fields() as $def ) {
					if ( $def->asked() ) {
						$this->field_defs[] = $def;
					}
				}
			}
		}
		return $this->field_defs;
	}

	private function offers_incomplete(): bool {
		$org = \RoosterLMS\Orgs\Registration\FieldValues::ready() && $this->ctx( 'org' ) > 0 ? Services::org_repo()->get( $this->ctx( 'org' ) ) : null;
		return null !== $org && \RoosterLMS\Orgs\Registration\FieldSet::for_settings( $org->settings )->stored;
	}

	public function filters(): array {
		$facets = $this->facets();
		$names  = $this->names();
		$out    = array();
		if ( count( $facets['roles'] ) > 1 ) {
			$options = array( '' => __( 'Any role', 'rooster-lms' ) );
			$org_row = Services::org_repo()->get( $this->ctx( 'org' ) );
			foreach ( MemberRole::cases() as $role ) {
				if ( isset( $facets['roles'][ $role->slug() ] ) ) {
					$options[ $role->slug() ] = \RoosterLMS\Orgs\ManagerTitles::role_label( $role, $org_row );
				}
			}
			$out[] = new Filter( 'role', __( 'Role', 'rooster-lms' ), $options, Filter::MULTI );
		}
		if ( count( $facets['job_roles'] ) > 1 ) {
			$options = array( '' => __( 'Any job role', 'rooster-lms' ) );
			foreach ( array_keys( $facets['job_roles'] ) as $id ) {
				$options[ (string) $id ] = '0' === (string) $id ? __( 'No job role', 'rooster-lms' ) : ( $names['job_roles'][ (int) $id ] ?? '#' . $id );
			}
			$out[] = new Filter( 'job_role', __( 'Job role', 'rooster-lms' ), $options, Filter::MULTI );
		}
		if ( count( $facets['locations'] ) > 1 ) {
			$labels  = $this->unit_labels();
			$options = array( '' => $labels[2] );
			foreach ( array_keys( $facets['locations'] ) as $id ) {
				$options[ (string) $id ] = '0' === (string) $id ? $labels[3] : ( $names['locations'][ (int) $id ] ?? '#' . $id );
			}
			$out[] = new Filter( 'location', $labels[0], $options, Filter::MULTI );
		}
		if ( count( $facets['statuses'] ) > 1 ) {
			$options = array( '' => __( 'Any staff status', 'rooster-lms' ) );
			foreach ( StaffStatus::ALL as $status ) {
				if ( isset( $facets['statuses'][ $status ] ) ) {
					$options[ $status ] = StaffStatus::label( $status );
				}
			}
			$out[] = new Filter( 'staff_status', __( 'Staff status', 'rooster-lms' ), $options, Filter::MULTI );
		}
		if ( $this->multi_unit() ) {
			$out[] = new Filter( 'has_extras', __( 'Members with several units', 'rooster-lms' ), array( '1' => __( 'Members with several units', 'rooster-lms' ) ), Filter::TOGGLE );
		}
		foreach ( $this->field_defs() as $def ) {
			$options = \RoosterLMS\Blocks\Tables\PortalMembersTable::field_options( $def );
			if ( array() !== $options ) {
				$out[] = new Filter( $def->sheet_key(), $def->shown(), $options );
			}
		}
		if ( $this->offers_incomplete() ) {
			$out[] = new Filter( 'incomplete', __( 'Incomplete', 'rooster-lms' ), array( '1' => __( 'Incomplete registration', 'rooster-lms' ) ), Filter::TOGGLE );
		}
		return $out;
	}

	public function local_filters(): array {
		$out = array();
		foreach ( $this->filters() as $filter ) {
			if ( in_array( $filter->key, array( 'role', 'job_role', 'location', 'staff_status', 'has_extras' ), true ) ) {
				$out[ $filter->key ] = array();
			}
		}
		return $out;
	}

	public function filter_values( mixed $row ): array {
		if ( ! $row instanceof MemberRow ) {
			return array();
		}
		$m     = $row->membership;
		$units = 0 === $m->location_id ? array( '0' => '0' ) : array();
		$extra = false;
		if ( array() !== $row->units ) {
			Services::org_unit_repo()->for_org( $this->ctx( 'org' ) );
		}
		foreach ( $row->units as $unit ) {
			foreach ( Services::org_unit_repo()->ancestor_ids( (int) $unit['id'] ) as $id ) {
				$units[ (string) $id ] = (string) $id;
			}
			$extra = $extra || empty( $unit['primary'] );
		}
		return array(
			'role'         => array_map( static fn( MemberRole $r ): string => $r->slug(), MemberRole::from_mask( $m->roles ) ),
			'job_role'     => array( (string) $m->job_role_id ),
			'location'     => array_values( $units ),
			'staff_status' => array( $row->staff_status ),
			'has_extras'   => $extra ? array( '1' ) : array(),
		);
	}

	public function local_sorts(): array {
		$text = array(
			'type' => 'text',
			'tie'  => 'dir',
		);
		return array(
			'email'        => $text,
			'job_role'     => $text,
			'location'     => $text,
			'staff_status' => array(
				'type' => 'number',
				'tie'  => 'dir',
			),
			'active_until' => array(
				'type' => 'date',
				'tie'  => 'dir',
			),
		);
	}

	public function sort_values( mixed $row ): array {
		if ( ! $row instanceof MemberRow ) {
			return array();
		}
		$m      = $row->membership;
		$role   = $this->sort_roles[ $m->job_role_id ] ?? null;
		$unit   = $this->sort_units[ $m->location_id ] ?? null;
		$passed = null !== $m->active_until && $m->active_until < $this->today;
		return array(
			'_id'          => $m->user_id,
			'email'        => $row->email,
			'job_role'     => null === $role ? '' : sprintf( '%05d %s', $role->position, $role->name ),
			'location'     => null === $unit ? '' : sprintf( '%05d %s', $unit->position, $unit->name ),
			'staff_status' => $m->status->value * 2 + ( $passed ? 1 : 0 ),
			'active_until' => (string) $m->active_until,
		);
	}

	public function multi_unit(): bool {
		$org = $this->ctx( 'org' );
		return $org > 0 && (bool) Services::org_repo()->get( $org )?->settings->multi_unit;
	}

	private function units_cell( MemberRow $item ): string {
		$names = $this->names();
		$out   = array();
		foreach ( $item->units as $unit ) {
			$label = (string) ( $names['locations'][ (int) $unit['id'] ] ?? '' );
			if ( '' === $label ) {
				continue;
			}
			$out[] = ! empty( $unit['primary'] )
				? '<span class="rooster-lms-member-unit is-primary" title="' . esc_attr__( 'Main unit', 'rooster-lms' ) . '"><span aria-hidden="true">★ </span>' . esc_html( $label ) . '<span class="screen-reader-text"> ' . esc_html__( '(main unit)', 'rooster-lms' ) . '</span></span>'
				: '<span class="rooster-lms-member-unit">' . esc_html( $label ) . '</span>';
		}
		$link = '';
		if ( $this->editable( $item ) ) {
			/* translators: %s: member's display name. */
			$link = ' <a class="rooster-lms-member-units-link" href="' . esc_url( add_query_arg( 'units_user', $item->membership->user_id, $this->base_url() ) . '#rooster-lms-member-units' ) . '" aria-label="' . esc_attr( sprintf( __( 'Units of %s', 'rooster-lms' ), $item->display_name ) ) . '">' . esc_html__( 'Units', 'rooster-lms' ) . '</a>';
		}
		return implode( ', ', $out ) . $link;
	}

	public function placement_form(): string {
		if ( ! $this->multi_unit() || array() === $this->items ) {
			return '';
		}
		$org     = $this->ctx( 'org' );
		$units   = UnitLabels::units( $org );
		$allowed = UnitLabels::selectable( $org, $units, \RoosterLMS\Orgs\Level::ALLOWS_MEMBERS );
		$paths   = UnitLabels::paths( $org, array_keys( $allowed ), Names::display_language() );
		if ( array() === $paths ) {
			return '';
		}
		$asked  = \RoosterLMS\Admin\Request::int( 'units_user' );
		$target = null;
		foreach ( $this->items as $item ) {
			if ( ! $this->editable( $item ) ) {
				continue;
			}
			if ( null === $target || $item->membership->user_id === $asked ) {
				$target = $item;
			}
			if ( $item->membership->user_id === $asked ) {
				break;
			}
		}
		if ( null === $target ) {
			return '';
		}
		$held    = array();
		$primary = 0;
		foreach ( $target->units as $unit ) {
			$id = (int) $unit['id'];
			if ( isset( $paths[ $id ] ) ) {
				$held[ $id ] = true;
				$primary     = ! empty( $unit['primary'] ) ? $id : $primary;
			}
		}
		$options = '';
		$mains   = '';
		foreach ( $paths as $id => $path ) {
			$options .= '<option value="' . esc_attr( (string) $id ) . '"' . selected( isset( $held[ $id ] ), true, false ) . '>' . esc_html( $path ) . '</option>';
			$mains   .= '<option value="' . esc_attr( (string) $id ) . '"' . selected( $primary, $id, false ) . '>' . esc_html( $path ) . '</option>';
		}
		$name  = '' !== $target->email ? $target->display_name . ' (' . $target->email . ')' : $target->display_name;
		$html  = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="' . esc_attr( \RoosterLMS\UI\Ui::filters_class( 'rooster-lms-member-units' ) ) . '" id="rooster-lms-member-units">';
		$html .= OrgHandlers::hidden_fields( 'rooster_lms_member_units', $org, 'members' );
		$html .= '<input type="hidden" name="user" value="' . esc_attr( (string) $target->membership->user_id ) . '" />';
		foreach ( array_keys( $held ) as $id ) {
			$html .= '<input type="hidden" name="shown[]" value="' . esc_attr( (string) $id ) . '" />';
		}
		/* translators: %s: a member's name (and e-mail address). */
		$html .= '<p class="rooster-lms-member-units__who"><strong>' . esc_html( sprintf( __( 'Member: %s', 'rooster-lms' ), $name ) ) . '</strong></p>';
		$select = esc_attr( \RoosterLMS\UI\Ui::select_class() );
		$html  .= \RoosterLMS\UI\Ui::filter_start( __( 'Units', 'rooster-lms' ), 'rooster-lms-units-list' );
		$html  .= '<select id="rooster-lms-units-list" name="units[]" class="' . $select . '" multiple="multiple" aria-describedby="rooster-lms-units-help">' . $options . '</select>' . \RoosterLMS\UI\Ui::filter_end();
		$html  .= \RoosterLMS\UI\Ui::filter_start( __( 'Main unit', 'rooster-lms' ), 'rooster-lms-units-primary' );
		$html  .= '<select id="rooster-lms-units-primary" name="primary" class="' . $select . '"><option value="0"' . selected( $primary, 0, false ) . '>' . esc_html__( 'The first unit chosen', 'rooster-lms' ) . '</option>' . $mains . '</select>' . \RoosterLMS\UI\Ui::filter_end();
		$html  .= '<p class="description" id="rooster-lms-units-help">' . esc_html__( 'Every unit the member belongs to: units left out are ended; none places the member at the organisation itself.', 'rooster-lms' ) . ' ' . esc_html__( 'Another member: the Units link on their row.', 'rooster-lms' ) . '</p>';
		$html  .= \RoosterLMS\UI\Ui::filter_actions( \RoosterLMS\UI\Ui::button( __( 'Save units', 'rooster-lms' ), 'secondary', array( 'type' => 'submit' ) ) );
		return $html . '</form>';
	}

	private function editable( MemberRow $item ): bool {
		if ( null === $this->editor ) {
			$this->editor = OrgScope::for_user( get_current_user_id() );
			$users        = array_map( static fn( MemberRow $r ): int => $r->membership->user_id, $this->items );
			\RoosterLMS\Orgs\ProtectedAccounts::prime( $users );
			$this->assigned = \RoosterLMS\Rest\MemberShapes::assignments( $this->editor, $this->ctx( 'org' ), $users );
		}
		return \RoosterLMS\Core\Capabilities::can_edit_member( $this->editor, $this->ctx( 'org' ), $item, $this->assigned[ $item->membership->user_id ] ?? array() );
	}

	public function search_label(): string {
		return __( 'Search members', 'rooster-lms' );
	}

	public function per_page_options(): array {
		return array( self::PER_PAGE );
	}

	public function default_order(): array {
		return array( 'name', 'asc' );
	}

	public function kind(): string {
		return 'list';
	}

	public function caption(): string {
		return __( 'Members', 'rooster-lms' );
	}

	public function empty_text( bool $filtered ): string {
		return __( 'No members found.', 'rooster-lms' );
	}

	public function table_class(): string {
		return 'rooster-lms-members-table';
	}

	public function can_view( int $user_id, array $context ): bool {
		$org = (int) ( $context['org'] ?? 0 );
		return $org > 0 && self::user_can( $user_id, AdminModule::ORGS_CAP ) && null !== Services::org_repo()->get( $org );
	}

	private function facets(): array {
		if ( null !== $this->facets ) {
			return $this->facets;
		}
		$this->facets = array(
			'roles'     => array(),
			'job_roles' => array(),
			'locations' => array(),
			'statuses'  => array(),
		);
		$org          = $this->ctx( 'org' );
		if ( $org <= 0 ) {
			return $this->facets;
		}
		global $wpdb;
		$rows = Db::rows(
			SqlPart::of(
				'SELECT roles, status, COALESCE(job_role_id, 0) AS job_role, COALESCE(location_id, 0) AS location, ( active_until IS NOT NULL AND active_until < %s ) AS expired, COUNT(*) AS n FROM %i WHERE org_id = %d AND left_at IS NULL',
				Clock::org_today( $org ),
				Db::table( 'org_members' ),
				$org
			)->add( $this->scope_where( 'location_id' ) )->add( ' GROUP BY roles, status, job_role, location, expired' )
		);
		foreach ( $rows as $row ) {
			$n = (int) $row['n'];
			foreach ( MemberRole::from_mask( (int) $row['roles'] ) as $role ) {
				$this->facets['roles'][ $role->slug() ] = ( $this->facets['roles'][ $role->slug() ] ?? 0 ) + $n;
			}
			$job                                 = (string) (int) $row['job_role'];
			$loc                                 = (string) (int) $row['location'];
			$this->facets['job_roles'][ $job ]   = ( $this->facets['job_roles'][ $job ] ?? 0 ) + $n;
			$this->facets['locations'][ $loc ]   = ( $this->facets['locations'][ $loc ] ?? 0 ) + $n;
			$state                               = MemberStatus::tryFrom( (int) $row['status'] ) ?? MemberStatus::ACTIVE;
			$status                              = MemberStatus::ACTIVE === $state ? ( (int) $row['expired'] ? StaffStatus::EXPIRED : StaffStatus::ACTIVE ) : $state->slug();
			$this->facets['statuses'][ $status ] = ( $this->facets['statuses'][ $status ] ?? 0 ) + $n;
		}
		if ( $this->multi_unit() ) {
			$none                      = $this->facets['locations']['0'] ?? 0;
			$this->facets['locations'] = array();
			foreach ( Services::placement_repo()->counts_by_unit( $org, null ) as $unit => $n ) {
				if ( (int) $unit > 0 && (int) $n > 0 ) {
					$this->facets['locations'][ (string) (int) $unit ] = (int) $n;
				}
			}
			if ( $none > 0 ) {
				$this->facets['locations']['0'] = $none;
			}
		}
		ksort( $this->facets['job_roles'] );
		ksort( $this->facets['locations'] );
		return $this->facets;
	}

	private function names(): array {
		if ( null !== $this->names ) {
			return $this->names;
		}
		$facets      = $this->facets();
		$this->names = array(
			'job_roles' => array(),
			'locations' => array(),
		);
		$jobs        = array_values( array_filter( array_map( 'intval', array_keys( $facets['job_roles'] ) ) ) );
		if ( array() !== $jobs ) {
			$this->names['job_roles'] = Services::job_role_repo()->names( $jobs, Names::display_language() );
		}
		$units = array_values( array_filter( array_map( 'intval', array_keys( $facets['locations'] ) ) ) );
		foreach ( $this->items as $item ) {
			foreach ( $item->units as $unit ) {
				$units[] = (int) $unit['id'];
			}
		}
		$units = array_values( array_unique( $units ) );
		if ( array() !== $units ) {
			$this->names['locations'] = UnitLabels::paths( $this->ctx( 'org' ), $units, Names::display_language() );
		}
		return $this->names;
	}

	private function unit_labels(): array {
		return UnitLabels::member_column( $this->ctx( 'org' ), Names::display_language() );
	}

	private function scope_where( string $column ): SqlPart {
		return OrgScope::for_user( get_current_user_id() )->unit_where( $this->ctx( 'org' ), $column, OrgScope::MANAGE_MASK );
	}

	public function page( TableQuery $q ): TablePage {
		global $wpdb;
		$org   = $this->ctx( 'org' );
		$today = Clock::org_today( $org );
		$joins = SqlPart::of(
			' LEFT JOIN %i u ON u.ID = m.user_id LEFT JOIN %i jr ON jr.id = m.job_role_id LEFT JOIN %i lo ON lo.id = m.location_id',
			$wpdb->users,
			Db::table( 'job_roles' ),
			Db::table( 'org_units' )
		);
		$where = SqlPart::of( ' WHERE m.org_id = %d AND m.left_at IS NULL', $org );
		$whole = true;
		$multi   = $this->multi_unit();
		$places  = $q->values( 'location' );
		$units   = $q->ints( 'location' );
		$no_unit = in_array( '0', $places, true );
		if ( $multi ) {
			$scope  = OrgScope::for_user( get_current_user_id() );
			$branch = \RoosterLMS\Orgs\Branch::where( $scope, $org, 'm', OrgScope::MANAGE_MASK, array() !== $units && ! $no_unit ? $units : null );
			$where = $where->add( $branch );
			$whole  = $branch->is_empty();
			if ( array() !== $units && $no_unit ) {
				$where = $where->add( SqlPart::or_none( 'm.location_id', \RoosterLMS\Orgs\Branch::where( $scope, $org, 'm', OrgScope::MANAGE_MASK, $units ), true ) );
			}
			if ( '1' === (string) $q->filter( 'has_extras' ) ) {
				$where = $where->add( Services::placement_repo()->has_extras_where( 'm', null ) );
				$whole = false;
			}
		} else {
			$branch = $this->scope_where( 'm.location_id' );
			$where = $where->add( $branch );
			$whole  = $branch->is_empty();
		}
		$roles = $q->values( 'role' );
		$role  = array() !== $roles ? MemberRole::mask_from_slugs( $roles ) : 0;
		if ( $role > 0 ) {
			$where = $where->add( SqlPart::of( ' AND ( m.roles & %d ) <> 0', $role ) );
			$whole = $whole && 0 !== ( $role & MemberRole::LEARNER->value );
		}
		$jobs = $q->values( 'job_role' );
		if ( array() !== $jobs ) {
			$ids   = $q->ints( 'job_role' );
			$where = $where->add( SqlPart::or_none( 'm.job_role_id', array() !== $ids ? SqlPart::and_in( 'm.job_role_id', $ids ) : null, in_array( '0', $jobs, true ) ) );
			$whole = false;
		}
		if ( array() !== $places ) {
			$whole = false;
			if ( ! $multi ) {
				$where = $where->add( SqlPart::or_none( 'm.location_id', array() !== $units ? OrgUnitRepository::subtree_where( 'm.location_id', $units ) : null, $no_unit ) );
			} elseif ( array() === $units ) {
				$where = $where->add( SqlPart::or_none( 'm.location_id', null, true ) );
			}
		}
		$statuses = array_values( array_intersect( $q->values( 'staff_status' ), StaffStatus::ALL ) );
		if ( array() !== $statuses ) {
			$where = $where->add( StaffStatus::where_any( 'm', $statuses, $today ) );
			$whole = false;
		}
		if ( '' !== $q->search ) {
			$term  = Fold::fold( $q->search );
			$where = $where->add( SqlPart::of( ' AND ( m.name_key LIKE %s OR u.user_email LIKE %s )', '% ' . $wpdb->esc_like( $term ) . '%', '%' . $wpdb->esc_like( $q->search ) . '%' ) );
			$whole = false;
		}
		$defs   = $this->field_defs();
		$ride = SqlPart::of( '' );
		$fsort  = null;
		$fields = \RoosterLMS\Blocks\Tables\PortalMembersTable::field_filters( $q, $defs );
		if ( array() !== $fields ) {
			$where = $where->add( \RoosterLMS\Orgs\Registration\FieldValues::where_sql( 'm', $org, $fields ) );
			$whole = false;
		}
		if ( $this->offers_incomplete() && '1' === (string) $q->filter( 'incomplete' ) ) {
			$org_row = Services::org_repo()->get( $org );
			if ( null !== $org_row ) {
				list( $missing, $test ) = \RoosterLMS\Orgs\Registration\FieldValues::incomplete_parts( 'm', $org_row, \RoosterLMS\Orgs\MemberRepository::failing_units( $org_row ) );
				$joins = $joins->add( $missing );
				$where = $where->add( $test );
				$whole                  = false;
			}
		}
		foreach ( $defs as $def ) {
			if ( $def->sheet_key() === $q->orderby ) {
				$fsort = $def;
			}
		}
		$parked = false;
		if ( array() !== $defs ) {
			$ride = SqlPart::of( ', ' )->add( \RoosterLMS\Orgs\Registration\FieldValues::ride_sql( 'm' ) );
			$org_row = Services::org_repo()->get( $org );
			$parked  = null !== $org_row && \RoosterLMS\Orgs\Registration\FieldSet::for_settings( $org_row->settings )->has_unique();
			$ride = $ride->add( $parked ? SqlPart::of( ', ' )->add( \RoosterLMS\Orgs\Registration\FieldValues::parked_sql( 'm' ) ) : SqlPart::of( '' ) );
		}
		$dir   = 'desc' === $q->order ? 'DESC' : 'ASC';
		$key   = null === $fsort ? SqlPart::of( '' ) : \RoosterLMS\Orgs\Registration\FieldValues::sort_key_sql( 'm', $fsort->id );
		$order = ! $key->is_empty() ? $key->add( ' IS NULL, ' )->add( $key )->add( ' ' . $dir . ', m.name_key ASC' ) : match ( $q->orderby ) {
			'email' => SqlPart::of( "COALESCE( u.user_email, '' ) = '', u.user_email " . $dir ),
			'job_role' => SqlPart::of( 'jr.id IS NULL, jr.position ' . $dir . ', jr.name ' . $dir ),
			'location' => SqlPart::of( 'lo.id IS NULL, lo.position ' . $dir . ', lo.name ' . $dir ),
			'staff_status' => SqlPart::of( 'm.status ' . $dir )->add( SqlPart::of( ', ( m.active_until IS NOT NULL AND m.active_until < %s ) ', $today ) )->add( $dir ),
			'active_until' => SqlPart::of( 'm.active_until IS NULL, m.active_until ' . $dir ),
			default => SqlPart::of( 'm.name_key ' . $dir ),
		};
		$table = SqlPart::of( 'FROM %i m', Db::table( 'org_members' ) );
		$hint = $whole && null === $fsort && ! in_array( $q->orderby, array( 'email', 'job_role', 'location', 'staff_status', 'active_until' ), true ) ? \RoosterLMS\Orgs\MemberRepository::NAME_INDEX : '';
		$rest = $joins->add( $where );
		$from = $table->add( $rest );
		if ( null !== $fsort && $branch->is_empty() && array() === $places ) {
			$rows = \RoosterLMS\Orgs\MemberRepository::field_sorted_rows( SqlPart::of( 'm.*, u.display_name AS rl_name, u.user_email AS rl_email' )->add( $ride ), $joins, $where, $org, $fsort, $dir, $q->per_page, $q->offset() );
		} else {
			$rows = Db::rows( SqlPart::of( 'SELECT m.*, u.display_name AS rl_name, u.user_email AS rl_email' )->add( $ride )->add( ' ' )->add( $table )->add( $hint )->add( $rest )->add( ' ORDER BY ' )->add( $order )->add( ', m.user_id ' . $dir )->add( SqlPart::of( ' LIMIT %d OFFSET %d', $q->per_page, $q->offset() ) ) );
		}
		$values = $ride->is_empty() ? array() : \RoosterLMS\Orgs\Registration\FieldValues::from_rows( $org, $rows );
		if ( null !== $q->known_total ) {
			$total = $q->known_total;
		} elseif ( 1 === $q->page && count( $rows ) < $q->per_page ) {
			$total = count( $rows );
		} else {
			$total = (int) Db::value( SqlPart::of( 'SELECT COUNT(*) ' )->add( $from ) );
		}
		$held  = $multi && array() !== $rows ? Services::placement_repo()->for_members( $org, array_map( static fn( array $r ): int => (int) $r['user_id'], $rows ), null ) : array();
		$items = array();
		foreach ( $rows as $row ) {
			$m       = Membership::from_row( $row );
			$deleted = null === $row['rl_name'];
			$units   = null;
			if ( isset( $held[ $m->user_id ] ) ) {
				$units = array();
				foreach ( $held[ $m->user_id ]['units'] as $unit ) {
					$units[] = array(
						'id'      => (int) $unit['unit'],
						'primary' => (bool) $unit['primary'],
					);
				}
			}
			$items[] = new MemberRow(
				$m,
				/* translators: %d: user ID. */
				$deleted ? sprintf( __( 'Deleted user #%d', 'rooster-lms' ), $m->user_id ) : (string) $row['rl_name'],
				$deleted ? '' : (string) $row['rl_email'],
				StaffStatus::effective( $m, $today ),
				$units,
				(bool) ( $held[ $m->user_id ]['covered'] ?? true ),
				$values[ $m->user_id ] ?? array(),
				$parked ? \RoosterLMS\Orgs\Registration\FieldValues::parse_parked( $row ) : array()
			);
		}
		$this->items  = $items;
		$users        = array_map( static fn( MemberRow $r ): int => $r->membership->user_id, $items );
		$this->grants = array() === $users ? array() : Services::grant_repo()->active_for_org_users( OrgScope::for_user( get_current_user_id() ), $org, $users );
		$courses      = array();
		foreach ( $this->grants as $grants ) {
			foreach ( $grants as $grant ) {
				$courses[] = $grant->course_id;
			}
		}
		$this->titles = array() === $courses ? array() : Services::posts()->titles( ObjectType::COURSE, $courses, Switcher::current() );
		$this->names();
		$roles            = array_filter( array_map( static fn( MemberRow $r ): int => $r->membership->job_role_id, $items ) );
		$this->today      = $today;
		$this->sort_roles = array() === $roles ? array() : Services::job_role_repo()->get_many( $roles );
		$this->sort_units = Services::org_unit_repo()->get_many( array_map( static fn( MemberRow $r ): int => $r->membership->location_id, $items ) );
		return new TablePage( $items, $total );
	}

	public function row( mixed $row ): string {
		if ( ! $row instanceof MemberRow ) {
			return '';
		}
		$m      = $row->membership;
		$names  = $this->names();
		$until  = null === $m->active_until ? '' : Format::date( $m->active_until . ' 00:00:00' );
		$fields = '';
		foreach ( $this->field_defs() as $def ) {
			$fields .= '<td>' . \RoosterLMS\Blocks\Tables\PortalMembersTable::field_cell( $def, $row ) . '</td>';
		}
		return sprintf(
			'<tr data-user="%1$d" data-status="%2$s"><td>%3$s</td><td>%4$s</td><td>%5$s</td><td>%6$s</td><td>%7$s</td><td>%8$s</td>%12$s<td>%9$s</td><td>%10$s</td><td>%11$s</td></tr>',
			(int) $m->user_id,
			esc_attr( $row->staff_status ),
			$this->name_cell( $row ),
			esc_html( $row->email ),
			esc_html( $m->job_role_id > 0 ? ( $names['job_roles'][ $m->job_role_id ] ?? '' ) : '' ),
			$this->multi_unit() ? $this->units_cell( $row ) : esc_html( $m->location_id > 0 ? ( $names['locations'][ $m->location_id ] ?? '' ) : '' ),
			\RoosterLMS\UI\Ui::kit_badge( StaffStatus::label( $row->staff_status ), self::status_variant( $row->staff_status ) . ' sm' ) ?? '<span class="rooster-lms-badge rooster-lms-badge--sm rooster-lms-badge--' . esc_attr( self::status_variant( $row->staff_status ) ) . '">' . esc_html( StaffStatus::label( $row->staff_status ) ) . '</span>',
			esc_html( $until ),
			$this->roles_cell( $row ),
			$this->courses_cell( $row ),
			$this->remove_cell( $row ),
			$fields
		);
	}

	private static function status_variant( string $status ): string {
		return match ( $status ) {
			StaffStatus::ACTIVE => 'success',
			StaffStatus::EXPIRED => 'warning',
			StaffStatus::GRADUATED => 'info',
			default => 'secondary',
		};
	}

	private function name_cell( MemberRow $item ): string {
		$user_id = $item->membership->user_id;
		$name    = esc_html( $item->display_name );
		if ( current_user_can( 'edit_user', $user_id ) ) {
			$url  = get_current_user_id() === $user_id ? get_edit_profile_url( $user_id ) : add_query_arg( 'user_id', $user_id, self_admin_url( 'user-edit.php' ) );
			$name = sprintf( '<a href="%1$s">%2$s</a>', esc_url( $url ), $name );
		}
		return '<strong>' . $name . '</strong>';
	}

	private function roles_cell( MemberRow $item ): string {
		if ( \RoosterLMS\UI\Ui::kit_markup() ) {
			return $this->roles_dialog_cell( $item );
		}
		$user_id = $item->membership->user_id;
		$html    = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="rooster-lms-inline-form">';
		$html   .= OrgHandlers::hidden_fields( 'rooster_lms_member_roles', $this->ctx( 'org' ), 'members' );
		$html   .= '<input type="hidden" name="user" value="' . esc_attr( (string) $user_id ) . '" />';
		$html   .= '<fieldset><legend class="screen-reader-text">' . esc_html(
			/* translators: %s: member's display name. */
			sprintf( __( 'Roles of %s', 'rooster-lms' ), $item->display_name )
		) . '</legend>';
		foreach ( MemberRole::cases() as $role ) {
			$html .= sprintf(
				'<label class="rooster-lms-role"><input type="checkbox" name="roles[]" value="%1$s"%2$s /> %3$s</label> ',
				esc_attr( $role->slug() ),
				checked( $item->membership->has( $role ), true, false ),
				esc_html( \RoosterLMS\Orgs\ManagerTitles::role_label( $role, Services::org_repo()->get( $this->ctx( 'org' ) ) ) )
			);
		}
		$html .= '</fieldset>';
		$html .= \RoosterLMS\UI\Ui::button(
			__( 'Save roles', 'rooster-lms' ),
			'secondary',
			array(
				'type' => 'submit',
				'size' => 'sm',
			)
		);
		return $html . '</form>';
	}

	private function roles_dialog_cell( MemberRow $item ): string {
		$user_id = $item->membership->user_id;
		$org     = Services::org_repo()->get( $this->ctx( 'org' ) );
		$id      = 'rooster-lms-member-roles-' . $user_id;
		$held    = array();
		$checks  = '';
		foreach ( MemberRole::cases() as $role ) {
			$label = \RoosterLMS\Orgs\ManagerTitles::role_label( $role, $org );
			if ( $item->membership->has( $role ) ) {
				$held[] = $label;
			}
			$checks .= \RoosterLMS\UI\Ui::check(
				'<input type="checkbox" name="roles[]" value="' . esc_attr( $role->slug() ) . '"' . checked( $item->membership->has( $role ), true, false ) . ' />',
				esc_html( $label ),
				array( 'class' => 'rooster-lms-role' )
			);
		}
		/* translators: %s: member's display name. */
		$title  = sprintf( __( 'Roles of %s', 'rooster-lms' ), $item->display_name );
		$dialog = \Rooster\Admin\Ui::dialog(
			$id,
			$title,
			OrgHandlers::hidden_fields( 'rooster_lms_member_roles', $this->ctx( 'org' ), 'members' )
				. '<input type="hidden" name="user" value="' . esc_attr( (string) $user_id ) . '" />'
				. \RoosterLMS\UI\Ui::checks( $checks ),
			array(
				'confirm' => __( 'Save roles', 'rooster-lms' ),
				'form'    => array(
					'method' => 'post',
					'action' => admin_url( 'admin-post.php' ),
				),
				'class'   => 'rooster-lms',
			)
		);
		$words  = array() === $held ? '<span class="rooster-lms-muted">' . esc_html__( 'None', 'rooster-lms' ) . '</span>' : esc_html( implode( ', ', $held ) );
		return '<span class="rooster-lms-member-roles">' . $words . '</span>'
			. '<div class="rooster-admin-table__actions" data-rl-row-actions=""><button type="button" class="rooster-admin-table__action" data-ra-dialog="' . esc_attr( $id ) . '" aria-haspopup="dialog">' . esc_html__( 'Edit', 'rooster-lms' ) . '<span class="screen-reader-text"> ' . esc_html( $title ) . '</span></button></div>'
			. $dialog;
	}

	private function courses_cell( MemberRow $item ): string {
		$user_id = $item->membership->user_id;
		$grants  = $this->grants[ $user_id ] ?? array();
		if ( array() === $grants ) {
			return '<p class="rooster-lms-muted">' . esc_html__( 'No courses assigned.', 'rooster-lms' ) . '</p>';
		}
		$html = '<ul class="rooster-lms-member-courses">';
		foreach ( $grants as $grant ) {
			$html .= '<li><span class="rooster-lms-course-title">' . esc_html( $this->titles[ $grant->course_id ]['title'] ?? '' ) . '</span> ';
			if ( \RoosterLMS\UI\Ui::kit_markup() ) {
				$html .= \RoosterLMS\Admin\RowActions::html(
					array(
						array(
							'key'         => 'revoke',
							'label'       => __( 'Revoke', 'rooster-lms' ),
							'url'         => OrgHandlers::link_url(
								'rooster_lms_grant_revoke',
								$this->ctx( 'org' ),
								'members',
								array(
									'user'   => $user_id,
									'course' => $grant->course_id,
								)
							),
							'confirm'     => __( 'Revoke this course? The learner keeps their progress.', 'rooster-lms' ),
							'destructive' => true,
						),
					)
				) . '</li>';
				continue;
			}
			$html .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="rooster-lms-inline-form">';
			$html .= OrgHandlers::hidden_fields( 'rooster_lms_grant_revoke', $this->ctx( 'org' ), 'members' );
			$html .= '<input type="hidden" name="user" value="' . esc_attr( (string) $user_id ) . '" />';
			$html .= '<input type="hidden" name="course" value="' . esc_attr( (string) $grant->course_id ) . '" />';
			$html .= '<button type="submit" class="button-link button-link-delete" data-rooster-lms-confirm="' . esc_attr__( 'Revoke this course? The learner keeps their progress.', 'rooster-lms' ) . '">' . esc_html__( 'Revoke', 'rooster-lms' ) . '</button>';
			$html .= '</form></li>';
		}
		return $html . '</ul>';
	}

	private function remove_cell( MemberRow $item ): string {
		if ( \RoosterLMS\UI\Ui::kit_markup() ) {
			return \RoosterLMS\Admin\RowActions::html(
				array(
					array(
						'key'         => 'remove',
						'label'       => __( 'Remove member', 'rooster-lms' ),
						'url'         => OrgHandlers::link_url( 'rooster_lms_member_remove', $this->ctx( 'org' ), 'members', array( 'user' => $item->membership->user_id ) ),
						'confirm'     => __( 'Remove this member? Their courses in this organisation are revoked; their progress is kept.', 'rooster-lms' ),
						'destructive' => true,
					),
				)
			);
		}
		$html  = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="rooster-lms-inline-form">';
		$html .= OrgHandlers::hidden_fields( 'rooster_lms_member_remove', $this->ctx( 'org' ), 'members' );
		$html .= '<input type="hidden" name="user" value="' . esc_attr( (string) $item->membership->user_id ) . '" />';
		$html .= '<button type="submit" class="button-link button-link-delete" data-rooster-lms-confirm="' . esc_attr__( 'Remove this member? Their courses in this organisation are revoked; their progress is kept.', 'rooster-lms' ) . '">' . esc_html__( 'Remove member', 'rooster-lms' ) . '</button>';
		return $html . '</form>';
	}

	public function assign_form(): string {
		$learners = '';
		foreach ( $this->items as $item ) {
			if ( $item->membership->has( MemberRole::LEARNER ) ) {
				$learners .= '<option value="' . esc_attr( (string) $item->membership->user_id ) . '">' . esc_html( '' !== $item->email ? $item->display_name . ' (' . $item->email . ')' : $item->display_name ) . '</option>';
			}
		}
		if ( '' === $learners ) {
			return '';
		}
		$org       = $this->ctx( 'org' );
		$catalogue = Services::catalogue_repo()->course_ids( OrgScope::for_user( get_current_user_id() ), $org );
		$catalogue = array_values( array_diff( $catalogue, array_keys( Services::course_repo()->archived_ids( $catalogue ) ) ) );
		$capped    = count( $catalogue ) > self::CATALOGUE_LIMIT;
		$catalogue = array_slice( $catalogue, 0, self::CATALOGUE_LIMIT );
		$titles    = array() === $catalogue ? array() : Services::posts()->titles( ObjectType::COURSE, $catalogue, Switcher::current() );
		$courses   = '';
		foreach ( $catalogue as $course_id ) {
			$courses .= '<option value="' . esc_attr( (string) $course_id ) . '">' . esc_html( $titles[ $course_id ]['title'] ?? '' ) . '</option>';
		}
		if ( '' === $courses ) {
			return '';
		}
		$html  = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="' . esc_attr( \RoosterLMS\UI\Ui::filters_class( 'rooster-lms-assign-course' ) ) . '">';
		$html .= OrgHandlers::hidden_fields( 'rooster_lms_grant_add', $org, 'members' );
		if ( \RoosterLMS\UI\Ui::kit_markup() ) {
			$html .= \Rooster\Admin\Ui::filter( __( 'Member', 'rooster-lms' ), '<select id="rooster-lms-assign-user" name="user" class="rooster-admin-select">' . $learners . '</select>', 'rooster-lms-assign-user' )
				. \Rooster\Admin\Ui::filter( __( 'Course to assign', 'rooster-lms' ), '<select id="rooster-lms-assign-course" name="course" class="rooster-admin-select">' . $courses . '</select>', 'rooster-lms-assign-course' )
				. \RoosterLMS\UI\Ui::filter_actions( \RoosterLMS\UI\Ui::button( __( 'Assign', 'rooster-lms' ), 'secondary', array( 'type' => 'submit' ) ) );
		} else {
			$html .= '<p><label for="rooster-lms-assign-user">' . esc_html__( 'Member', 'rooster-lms' ) . '</label> ';
			$html .= '<select id="rooster-lms-assign-user" name="user" class="rooster-lms-select">' . $learners . '</select> ';
			$html .= '<label for="rooster-lms-assign-course">' . esc_html__( 'Course to assign', 'rooster-lms' ) . '</label> ';
			$html .= '<select id="rooster-lms-assign-course" name="course" class="rooster-lms-select">' . $courses . '</select> ';
			$html .= '<button type="submit" class="rooster-lms-button rooster-lms-button--secondary">' . esc_html__( 'Assign', 'rooster-lms' ) . '</button></p>';
		}
		if ( $capped ) {
			$html .= '<p class="description">' . esc_html(
				sprintf(
					/* translators: %d: number of courses offered. */
					_n( 'The first %d catalogue course is offered here.', 'The first %d catalogue courses are offered here.', self::CATALOGUE_LIMIT, 'rooster-lms' ),
					self::CATALOGUE_LIMIT
				)
			) . '</p>';
		}
		return $html . '</form>';
	}
}

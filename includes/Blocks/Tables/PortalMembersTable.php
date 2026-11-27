<?php

namespace RoosterLMS\Blocks\Tables;

use RoosterLMS\Blocks\Markup;
use RoosterLMS\Blocks\PortalData;
use RoosterLMS\Content\CourseRepository;
use RoosterLMS\Core\Capabilities;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Orgs\Level;
use RoosterLMS\Orgs\MemberListQuery;
use RoosterLMS\Orgs\MemberRole;
use RoosterLMS\Orgs\MemberRow;
use RoosterLMS\Orgs\OrgScope;
use RoosterLMS\Orgs\ProtectedAccounts;
use RoosterLMS\Orgs\Registration\FieldDef;
use RoosterLMS\Orgs\Registration\FieldSet;
use RoosterLMS\Orgs\Registration\FieldValues;
use RoosterLMS\Orgs\RoleAssignment;
use RoosterLMS\Orgs\StaffStatus;
use RoosterLMS\Orgs\UnitLabels;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\Filter;
use RoosterLMS\UI\TablePage;
use RoosterLMS\UI\TableQuery;
use RoosterLMS\UI\TableSource;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class PortalMembersTable extends PortalTable implements TableSource {

	public const ID = 'portal.members';

	private const ROLE_BADGES = array(
		'manager'    => 'primary',
		'instructor' => 'info',
		'reporter'   => 'mono',
		'learner'    => 'secondary',
	);

	private const STATUS_BADGES = array(
		'active'    => 'success',
		'expired'   => 'warning',
		'graduated' => 'info',
		'inactive'  => 'secondary',
	);

	private const NULL_FIRST = -1000000000;

	private ?array $job_roles = null;

	private ?array $locations = null;

	private array $row_names = array(
		'job_roles' => array(),
		'locations' => array(),
	);

	private array $assignments = array();

	private array $in_scope = array();

	private array $listed = array();

	private ?int $known_members = null;

	private array $memo = array();

	private array $name_rank = array();

	private array $positions = array(
		'roles' => array(),
		'units' => array(),
	);

	public function with_known_members( int $members ): self {
		$this->known_members = max( 0, $members );
		return $this;
	}

	public function id(): string {
		return self::ID;
	}

	public function with_names( array $job_roles, array $locations ): self {
		$copy            = clone $this;
		$copy->job_roles = $job_roles;
		$copy->locations = $locations;
		return $copy;
	}

	public function job_roles(): array {
		if ( null === $this->job_roles ) {
			$lang  = PortalData::name_lang( Switcher::current() );
			$names = array();
			foreach ( Services::job_role_repo()->for_org( $this->org_id() ) as $role ) {
				$names[ $role->id ] = $role->name;
			}
			if ( '' !== $lang && array() !== $names ) {
				$names = Services::job_role_repo()->names( array_keys( $names ), $lang ) + $names;
			}
			$this->job_roles = $names;
		}
		return $this->job_roles;
	}

	public function locations(): array {
		if ( null === $this->locations ) {
			$org = $this->org_id();
			$units           = UnitLabels::units( $org, $this->scope()->unit_scope( $org, OrgScope::MANAGE_MASK ) );
			$names           = UnitLabels::names( $units, Switcher::current() );
			$top             = array() === $units ? 0 : min( array_map( static fn( $unit ): int => $unit->depth, $units ) );
			$this->locations = array();
			foreach ( $units as $unit ) {
				$this->locations[ $unit->id ] = str_repeat( '— ', max( 0, $unit->depth - $top ) ) . (string) ( $names[ $unit->id ] ?? $unit->name );
			}
		}
		return $this->locations;
	}

	private function unit_labels(): array {
		if ( ! isset( $this->memo['labels'] ) ) {
			$words                 = UnitLabels::member_column( $this->org_id(), Switcher::current() );
			$this->memo['labels'] = array( $words[0], $words[2] );
		}
		return $this->memo['labels'];
	}

	public function columns(): array {
		$out = array(
			new Column( 'name', __( 'Name', 'rooster-lms' ), true, 'start', false ),
			new Column( 'email', __( 'E-mail', 'rooster-lms' ), true ),
			new Column( 'roles', __( 'Roles', 'rooster-lms' ) ),
			new Column( 'job_role', __( 'Job role', 'rooster-lms' ), true ),
			new Column( 'location', $this->unit_labels()[0], true, 'start', true, false ),
			new Column( 'staff_status', __( 'Staff status', 'rooster-lms' ), true ),
			new Column( 'active_until', __( 'Active until', 'rooster-lms' ), true ),
		);
		foreach ( $this->field_defs() as $def ) {
			$out[] = new Column( $def->sheet_key(), $def->shown(), in_array( $def->kind, array( 'text', 'number', 'date' ), true ), 'start', true, false );
		}
		$out[] = new Column( 'actions', __( 'Actions', 'rooster-lms' ), false, 'end', false, true, false, true );
		return $out;
	}

	private function field_defs(): array {
		if ( ! isset( $this->memo['fields'] ) ) {
			$org                  = FieldValues::ready() ? Services::org_repo()->get( $this->org_id() ) : null;
			$this->memo['fields'] = array();
			if ( null !== $org && FieldSet::for_settings( $org->settings )->has_fields() ) {
				foreach ( FieldSet::of( $org, PortalData::name_lang( Switcher::current() ) )->fields() as $def ) {
					if ( $def->asked() ) {
						$this->memo['fields'][] = $def;
					}
				}
			}
		}
		return $this->memo['fields'];
	}

	private function offers_incomplete(): bool {
		$org = FieldValues::ready() ? Services::org_repo()->get( $this->org_id() ) : null;
		return null !== $org && FieldSet::for_settings( $org->settings )->stored;
	}

	public function filters(): array {
		if ( isset( $this->memo['filters'] ) ) {
			return $this->memo['filters'];
		}
		$roles = array( '' => __( 'Any role', 'rooster-lms' ) );
		$org   = Services::org_repo()->get( $this->org_id() );
		foreach ( MemberRole::cases() as $case ) {
			$roles[ $case->slug() ] = \RoosterLMS\Orgs\ManagerTitles::role_label( $case, $org );
		}
		$out = array( new Filter( 'role', __( 'Role', 'rooster-lms' ), $roles, Filter::MULTI ) );
		if ( array() !== $this->job_roles() ) {
			$out[] = new Filter( 'job_role', __( 'Job role', 'rooster-lms' ), array( '' => __( 'Any job role', 'rooster-lms' ) ) + self::keyed( $this->job_roles() ), Filter::MULTI );
		}
		if ( array() !== $this->locations() ) {
			$labels = $this->unit_labels();
			$out[]  = new Filter( 'location', $labels[0], array( '' => $labels[1] ) + self::keyed( $this->locations() ), Filter::MULTI );
		}
		$staff = array( '' => __( 'Any staff status', 'rooster-lms' ) );
		foreach ( StaffStatus::ALL as $slug ) {
			$staff[ $slug ] = StaffStatus::label( $slug );
		}
		$out[] = new Filter( 'staff', __( 'Staff status', 'rooster-lms' ), $staff, Filter::MULTI );
		if ( $this->offers_has_extras() ) {
			$out[] = new Filter( 'has_extras', __( 'Members with several units', 'rooster-lms' ), array( '1' => __( 'Members with several units', 'rooster-lms' ) ), Filter::TOGGLE );
		}
		foreach ( $this->field_defs() as $def ) {
			$options = self::field_options( $def );
			if ( array() !== $options ) {
				$out[] = new Filter( $def->sheet_key(), $def->shown(), $options );
			}
		}
		if ( $this->offers_incomplete() ) {
			$out[] = new Filter( 'incomplete', __( 'Incomplete', 'rooster-lms' ), array( '1' => __( 'Incomplete registration', 'rooster-lms' ) ), Filter::TOGGLE, '', __( 'Members whose registration is not complete: a required answer is missing (a registration field, the job role or the unit), or an answer is kept aside because another member already has it.', 'rooster-lms' ) );
		}
		$this->memo['filters'] = $out;
		return $out;
	}

	public function multi_unit(): bool {
		return $this->scope()->multi_unit( $this->org_id() );
	}

	public function offers_has_extras(): bool {
		if ( isset( $this->memo['extras'] ) ) {
			return $this->memo['extras'];
		}
		if ( ! $this->multi_unit() ) {
			$this->memo['extras'] = false;
		} elseif ( ! $this->unit_scoped() ) {
			$this->memo['extras'] = true;
		} else {
			$org                  = $this->org_id();
			$units                = UnitLabels::units( $org, $this->scope()->unit_scope( $org, OrgScope::MANAGE_MASK ) );
			$this->memo['extras'] = count( UnitLabels::selectable( $org, $units, Level::ALLOWS_MEMBERS ) ) >= 2;
		}
		return $this->memo['extras'];
	}

	private function units_cell( MemberRow $row ): string {
		$ids   = array_map( static fn( array $u ): int => (int) $u['id'], $row->units );
		$paths = array() === $ids ? array() : $this->unit_paths( $ids );
		$out   = array();
		foreach ( $row->units as $unit ) {
			$label = (string) ( $this->row_names['locations'][ (int) $unit['id'] ] ?? $paths[ (int) $unit['id'] ] ?? '' );
			if ( '' === $label ) {
				continue;
			}
			$out[] = ! empty( $unit['primary'] )
				? '<span class="rooster-lms-org-members__unit is-primary" title="' . esc_attr__( 'Main unit', 'rooster-lms' ) . '"><span aria-hidden="true">★ </span>' . esc_html( $label ) . '<span class="screen-reader-text"> ' . esc_html__( '(main unit)', 'rooster-lms' ) . '</span></span>'
				: '<span class="rooster-lms-org-members__unit">' . esc_html( $label ) . '</span>';
		}
		return implode( '<span class="rooster-lms-org-members__unit-sep">, </span>', $out );
	}

	private static function units_data( MemberRow $row ): string {
		$ids     = array_map( static fn( array $u ): int => (int) $u['id'], $row->units );
		$primary = 0;
		foreach ( $row->units as $unit ) {
			if ( ! empty( $unit['primary'] ) ) {
				$primary = (int) $unit['id'];
			}
		}
		return ' data-units="' . esc_attr( implode( ',', $ids ) ) . '" data-primary="' . esc_attr( (string) $primary ) . '"';
	}

	public static function field_options( FieldDef $def ): array {
		/* translators: %s: a registration field's label. */
		$any = array( '' => sprintf( __( 'Any %s', 'rooster-lms' ), $def->shown() ) );
		if ( 'yesno' === $def->kind ) {
			return $any + array(
				'1' => __( 'Yes', 'rooster-lms' ),
				'0' => __( 'No', 'rooster-lms' ),
			);
		}
		if ( 'select' !== $def->kind ) {
			return array();
		}
		$options = array();
		foreach ( $def->active_options() as $opt ) {
			$options[ (string) (int) $opt['id'] ] = (string) ( $opt['shown'] ?? $opt['label'] );
		}
		if ( ! $def->ordered ) {
			uasort( $options, static fn( string $a, string $b ): int => \RoosterLMS\I18n\Collate::compare( $a, $b ) );
		}
		return $any + $options;
	}

	public static function field_filters( TableQuery $q, array $defs ): array {
		$out = array();
		foreach ( $defs as $def ) {
			$value = $q->filter( $def->sheet_key() );
			if ( is_string( $value ) && '' !== $value && in_array( $def->kind, array( 'select', 'yesno' ), true ) ) {
				$out[ $def->sheet_key() ] = $value;
			}
		}
		return $out;
	}

	private static function keyed( array $names ): array {
		$out = array();
		foreach ( $names as $id => $name ) {
			$out[ (string) $id ] = $name;
		}
		return $out;
	}

	public function local_filters(): array {
		$out = array();
		foreach ( $this->filters() as $filter ) {
			$out[ $filter->key ] = array();
		}
		return $out;
	}

	public function local_cap(): int {
		return min( parent::local_cap(), \RoosterLMS\Orgs\MemberRepository::MAX_PER_PAGE );
	}

	public function filter_values( mixed $row ): array {
		if ( ! $row instanceof MemberRow ) {
			return array();
		}
		$m      = $row->membership;
		$multi  = $this->multi_unit();
		$placed = $multi ? $row->units : ( $row->location_id > 0 ? array( array( 'id' => $row->location_id ) ) : array() );
		$units  = array();
		if ( array() !== $placed ) {
			Services::org_unit_repo()->for_org( $this->org_id() );
		}
		$extra = false;
		foreach ( $placed as $unit ) {
			foreach ( Services::org_unit_repo()->ancestor_ids( (int) $unit['id'] ) as $id ) {
				$units[ (string) $id ] = (string) $id;
			}
			$extra = $extra || empty( $unit['primary'] );
		}
		$out = array(
			'role'     => array_map( static fn( MemberRole $r ): string => $r->slug(), MemberRole::from_mask( $m->roles ) ),
			'job_role' => array( (string) $row->job_role_id ),
			'location' => array_values( $units ),
			'staff'    => array( $row->staff_status ),
		);
		if ( $this->offers_has_extras() ) {
			$several           = $this->unit_scoped() ? count( $row->units ) >= 2 : $extra;
			$out['has_extras'] = $several ? array( '1' ) : array();
		}
		foreach ( $this->field_defs() as $def ) {
			$keys = $this->option_keys( $def );
			if ( array() === $keys ) {
				continue;
			}
			$stored                   = in_array( $def->id, $row->parked, true ) ? null : ( $row->fields[ $def->id ] ?? null );
			$vkey                     = null === $stored ? null : FieldValues::vkey( $def, (string) $stored );
			$out[ $def->sheet_key() ] = null === $vkey ? array() : array_map( 'strval', array_keys( array_filter( $keys, static fn( string $k ): bool => $k === $vkey ) ) );
		}
		if ( $this->offers_incomplete() ) {
			$out['incomplete'] = true === $row->incomplete ? array( '1' ) : array();
		}
		return $out;
	}

	private function option_keys( FieldDef $def ): array {
		if ( ! isset( $this->memo['keys'][ $def->id ] ) ) {
			$keys = array();
			foreach ( array_keys( self::field_options( $def ) ) as $option ) {
				$option = (string) $option;
				if ( '' === $option ) {
					continue;
				}
				$value           = FieldValues::canonical( $def, $option );
				$keys[ $option ] = null === $value ? '' : FieldValues::vkey( $def, $value );
			}
			$this->memo['keys'][ $def->id ] = array_filter( $keys, static fn( string $k ): bool => '' !== $k );
		}
		return $this->memo['keys'][ $def->id ];
	}

	public function local_sorts(): array {
		if ( array() === $this->name_rank ) {
			return array();
		}
		$by = static fn( string $type, string $tie = 'asc' ): array => array(
			'type' => $type,
			'tie'  => $tie,
		);
		return array(
			'name'         => $by( 'number', '' ),
			'email'        => $by( 'text' ),
			'job_role'     => $by( 'number' ),
			'location'     => $by( 'number' ),
			'staff_status' => $by( 'number' ),
			'active_until' => $by( 'date' ),
		);
	}

	public function sort_values( mixed $row ): array {
		if ( ! $row instanceof MemberRow ) {
			return array();
		}
		$m    = $row->membership;
		$rank = $this->name_rank[ $m->user_id ] ?? null;
		$unit = $this->sort_unit( $row );
		return array(
			'_id'          => $rank,
			'name'         => $rank,
			'email'        => $row->email,
			'job_role'     => $this->positions['roles'][ $row->job_role_id ] ?? self::NULL_FIRST,
			'location'     => $this->positions['units'][ $unit ] ?? self::NULL_FIRST,
			'staff_status' => $m->status->value,
			'active_until' => null !== $row->active_until && '' !== $row->active_until ? $row->active_until : '0000-00-00',
		);
	}

	private function sort_unit( MemberRow $row ): int {
		if ( $this->multi_unit() && $this->unit_scoped() ) {
			return (int) ( $row->units[0]['id'] ?? 0 );
		}
		return $row->location_id;
	}

	private function note_order( TableQuery $q, array $rows, int $total, bool $plain ): void {
		if ( $plain && in_array( $q->orderby, array( '', 'name' ), true ) ) {
			$first = ( max( 1, $q->page ) - 1 ) * max( 1, $q->per_page );
			foreach ( $rows as $i => $row ) {
				$this->name_rank[ $row->membership->user_id ] = 'desc' === $q->order ? $total - 1 - ( $first + $i ) : $first + $i;
			}
		}
		$roles = array();
		$units = array();
		foreach ( $rows as $row ) {
			if ( $row->job_role_id > 0 && ! isset( $this->positions['roles'][ $row->job_role_id ] ) ) {
				$roles[] = $row->job_role_id;
			}
			$unit = $this->sort_unit( $row );
			if ( $unit > 0 && ! isset( $this->positions['units'][ $unit ] ) ) {
				$units[] = $unit;
			}
		}
		if ( array() !== $roles ) {
			foreach ( Services::job_role_repo()->get_many( array_values( array_unique( $roles ) ) ) as $id => $role ) {
				$this->positions['roles'][ (int) $id ] = $role->position;
			}
		}
		if ( array() !== $units ) {
			foreach ( Services::org_unit_repo()->get_many( array_values( array_unique( $units ) ) ) as $id => $unit ) {
				$this->positions['units'][ (int) $id ] = $unit->position;
			}
		}
	}

	public function default_order(): array {
		return array( 'name', 'asc' );
	}

	public function search_label(): string {
		return __( 'Search members', 'rooster-lms' );
	}

	public function kind(): string {
		return 'list';
	}

	public function caption(): string {
		return __( 'Members', 'rooster-lms' );
	}

	public function empty_text( bool $filtered ): string {
		return $filtered ? __( 'No members match these filters.', 'rooster-lms' ) : __( 'This organisation has no members yet.', 'rooster-lms' );
	}

	public function table_class(): string {
		return 'rooster-lms-report__table rooster-lms-org-members__table';
	}

	public function source(): TableSource {
		return $this;
	}

	public function can_view( int $user_id, array $context ): bool {
		$org = (int) ( $context['org'] ?? 0 );
		return $user_id > 0 && $org > 0 && OrgScope::for_user( $user_id )->can_manage_members( $org );
	}

	public function page( TableQuery $q ): TablePage {
		$roles = $q->values( 'role' );
		$multi  = $this->multi_unit();
		$extras = $multi && $this->offers_has_extras() && '1' === (string) $q->filter( 'has_extras' );
		$defs       = $this->field_defs();
		$fields     = self::field_filters( $q, $defs );
		$incomplete = $this->offers_incomplete() && '1' === (string) $q->filter( 'incomplete' );
		$plain = '' === trim( $q->search ) && array() === $roles && array() === $q->ints( 'job_role' ) && array() === $q->ints( 'location' ) && array() === $q->values( 'staff' ) && ! $extras && array() === $fields && ! $incomplete;
		$known = $q->known_total;
		if ( null === $known && null !== $this->known_members && $plain ) {
			$known = $this->known_members;
		}
		try {
			$result = Services::member_repo()->page(
				$this->scope(),
				$this->org_id(),
				new MemberListQuery(
					$q->search,
					array() !== $roles ? MemberRole::mask_from_slugs( $roles ) : 0,
					$q->page,
					$q->per_page,
					0,
					0,
					'',
					'' !== $q->orderby ? $q->orderby : 'name',
					$q->order,
					$known,
					$q->ints( 'job_role' ),
					$q->ints( 'location' ),
					$q->values( 'staff' ),
					array(),
					$extras,
					$fields,
					$incomplete,
					array() !== $defs,
					$this->offers_incomplete()
				)
			);
		} catch ( DomainError $e ) {
			return new TablePage( array(), 0 );
		}
		$rows = $result['rows'];
		$this->note_order( $q, $rows, (int) $result['total'], $plain );
		$users = array_map( static fn( MemberRow $r ): int => $r->membership->user_id, $rows );
		ProtectedAccounts::prime( $users );
		if ( $this->unit_scoped() && array() !== $users ) {
			$units = array();
			foreach ( $this->assignments( $users ) as $assigned ) {
				$units += $assigned;
			}
			$this->scope()->prime_units( array_keys( $units ) );
			foreach ( $rows as $row ) {
				if ( $multi ) {
					$this->listed[ $row->membership->user_id ] = true;
				} else {
					$this->in_scope[ $row->membership->user_id . ':' . $row->location_id ] = true;
				}
			}
		}
		$roles  = array();
		$places = array();
		foreach ( $rows as $row ) {
			if ( $row->job_role_id > 0 && ! isset( $this->job_roles()[ $row->job_role_id ] ) ) {
				$roles[] = $row->job_role_id;
			}
			if ( $multi ) {
				foreach ( $row->units as $unit ) {
					$places[] = (int) $unit['id'];
				}
			} elseif ( $row->location_id > 0 ) {
				$places[] = $row->location_id;
			}
		}
		$lang = PortalData::name_lang( Switcher::current() );
		if ( array() !== $roles ) {
			foreach ( Services::job_role_repo()->names( $roles, $lang ) as $id => $name ) {
				$this->row_names['job_roles'][ (int) $id ] = $name;
			}
		}
		if ( array() !== $places ) {
			$this->row_names['locations'] = $this->unit_paths( $places ) + $this->row_names['locations'];
		}
		return new TablePage( $rows, (int) $result['total'] );
	}

	private function unit_paths( array $unit_ids ): array {
		return UnitLabels::paths( $this->org_id(), $unit_ids, Switcher::current() );
	}

	private function unit_scoped(): bool {
		$scope = $this->scope();
		return ! $scope->is_site_wide() && ! $scope->can_manage( $this->org_id() );
	}

	private function assignments( array $user_ids ): array {
		$user_ids = CourseRepository::ids( $user_ids );
		$miss     = array_values( array_diff( $user_ids, array_keys( $this->assignments ) ) );
		if ( array() !== $miss ) {
			foreach ( $miss as $user_id ) {
				$this->assignments[ $user_id ] = array();
			}
			foreach ( \RoosterLMS\Rest\MemberShapes::assignments( $this->scope(), $this->org_id(), $miss ) as $user => $units ) {
				$this->assignments[ (int) $user ] = $units;
			}
		}
		$out = array();
		foreach ( $user_ids as $user_id ) {
			$out[ $user_id ] = $this->assignments[ $user_id ] ?? array();
		}
		return $out;
	}

	public function row( mixed $row ): string {
		if ( ! $row instanceof MemberRow ) {
			return '';
		}
		$m      = $row->membership;
		$job    = $row->job_role_id > 0 ? ( $this->job_roles()[ $row->job_role_id ] ?? $this->row_names['job_roles'][ $row->job_role_id ] ?? '' ) : '';
		$place  = $row->location_id > 0 ? ( $this->row_names['locations'][ $row->location_id ] ?? $this->unit_paths( array( $row->location_id ) )[ $row->location_id ] ?? '' ) : '';
		$badges = '';
		$slugs  = array();
		$org    = MemberRole::MANAGER->value === ( $m->roles & MemberRole::MANAGER->value ) ? Services::org_repo()->get( $this->org_id() ) : null;
		foreach ( MemberRole::from_mask( $m->roles ) as $role ) {
			$slugs[] = $role->slug();
			$badges .= Ui::badge( \RoosterLMS\Orgs\ManagerTitles::role_label( $role, $org ), ( self::ROLE_BADGES[ $role->slug() ] ?? 'secondary' ) . ' sm' ) . ' ';
		}
		$status   = StaffStatus::label( $row->staff_status );
		$variant  = self::STATUS_BADGES[ $row->staff_status ] ?? 'secondary';
		$until    = Markup::day( $row->active_until );
		$editable = $this->editable( $row );
		$multi    = $this->multi_unit();
		$location = $multi ? (int) ( ! empty( $row->units[0]['primary'] ) ? $row->units[0]['id'] : 0 ) : $row->location_id;
		$data     = ' data-user="' . esc_attr( (string) $m->user_id ) . '" data-name="' . esc_attr( $row->display_name ) . '"'
			. ' data-job-role="' . esc_attr( (string) $row->job_role_id ) . '" data-location="' . esc_attr( (string) $location ) . '"'
			. ' data-status="' . esc_attr( \RoosterLMS\UI\States::word( $m->status->slug() ) ) . '" data-active-until="' . esc_attr( (string) $row->active_until ) . '"'
			. ' data-roles="' . esc_attr( implode( ',', $slugs ) ) . '"'
			. ( $multi ? self::units_data( $row ) : '' );
		if ( $editable ) {
			$status_cell = '<button type="button" class="rooster-lms-badge rooster-lms-badge--' . esc_attr( $variant ) . ' rooster-lms-org-members__status" data-wp-on--click="actions.editMember" data-focus="status"' . $data
				. ' aria-label="' . esc_attr( sprintf( /* translators: 1: staff status, 2: member's name. */ __( '%1$s: change the status of %2$s', 'rooster-lms' ), $status, $row->display_name ) ) . '">' . esc_html( $status ) . '</button>';
		} else {
			$status_cell = Ui::badge( $status, $variant );
		}
		if ( '' !== $until ) {
			/* translators: %s: a date. */
			$status_cell .= '<span class="rooster-lms-org-members__until">' . esc_html( sprintf( __( 'until %s', 'rooster-lms' ), $until ) ) . '</span>';
		}
		$actions = '';
		if ( $editable ) {
			$actions .= '<button type="button" class="rooster-lms-button rooster-lms-button--outline rooster-lms-button--sm" data-wp-on--click="actions.editMember"' . $data . '>' . esc_html__( 'Edit', 'rooster-lms' ) . '</button> ';
			$actions .= '<button type="button" class="rooster-lms-button rooster-lms-button--dim rooster-lms-button--destructive rooster-lms-button--sm" data-wp-on--click="actions.askRemove" data-dialog="remove"' . $data . '>' . esc_html__( 'Remove', 'rooster-lms' ) . '</button>';
			if ( $this->deletes_accounts() ) {
				$actions .= ' <button type="button" class="rooster-lms-button rooster-lms-button--destructive rooster-lms-button--sm" data-wp-on--click="actions.askRemove" data-dialog="delete"' . $data . '>' . esc_html__( 'Delete account', 'rooster-lms' ) . '</button>';
			}
		}
		return '<tr data-user="' . esc_attr( (string) $m->user_id ) . '" data-job-role="' . esc_attr( (string) $row->job_role_id ) . '" data-location="' . esc_attr( (string) $location ) . '" data-staff-status="' . esc_attr( $row->staff_status ) . '">'
			. '<th scope="row">' . esc_html( $row->display_name ) . '</th>'
			. '<td>' . esc_html( $row->email ) . '</td>'
			. '<td>' . trim( $badges ) . '</td>'
			. '<td>' . esc_html( $job ) . '</td>'
			. '<td>' . ( $multi ? $this->units_cell( $row ) : esc_html( $place ) ) . '</td>'
			. '<td>' . $status_cell . '</td>'
			. '<td>' . esc_html( $until ) . '</td>'
			. $this->field_cells( $row )
			. '<td class="rooster-lms-org-members__actions">' . $actions . '</td>'
			. '</tr>';
	}

	private function field_cells( MemberRow $row ): string {
		$out = '';
		foreach ( $this->field_defs() as $def ) {
			$out .= '<td>' . self::field_cell( $def, $row ) . '</td>';
		}
		return $out;
	}

	public static function field_cell( FieldDef $def, MemberRow $row ): string {
		$html = esc_html( FieldValues::display( $def, (string) ( $row->fields[ $def->id ] ?? '' ) ) );
		if ( in_array( $def->id, $row->parked, true ) ) {
			$html .= ' <span class="rooster-lms-badge rooster-lms-badge--sm rooster-lms-badge--warning" title="' . esc_attr__( 'Kept aside: another member already has this value.', 'rooster-lms' ) . '">' . esc_html__( 'Kept aside', 'rooster-lms' ) . '</span>';
		}
		return $html;
	}

	public function editable( MemberRow $row ): bool {
		$user  = $row->membership->user_id;
		$scope = $this->scope();
		$org   = $this->org_id();
		if ( $scope->is_site_wide() || $scope->can_manage( $org ) || ! Capabilities::can_edit_member( $scope, $org, $row, array() ) ) {
			return Capabilities::can_edit_member( $scope, $org, $row, array() );
		}
		if ( $this->multi_unit() ) {
			if ( ! isset( $this->listed[ $user ] ) ) {
				return false;
			}
		} elseif ( ! isset( $this->in_scope[ $user . ':' . $row->location_id ] ) && ! $scope->can_manage_unit( $org, $row->location_id ) ) {
			return false;
		}
		$assigned = $this->assignments( array( $user ) )[ $user ] ?? array();
		return Capabilities::can_edit_member( $scope, $org, $row, $assigned );
	}

	public function deletes_accounts(): bool {
		return $this->scope()->is_site_wide() && current_user_can( 'delete_users' );
	}
}

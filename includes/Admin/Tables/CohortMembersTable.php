<?php

namespace RoosterLMS\Admin\Tables;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\OrgAssessments;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Fold;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Orgs\Cohort;
use RoosterLMS\Orgs\Branch;
use RoosterLMS\Orgs\UnitLabels;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\Filter;
use RoosterLMS\UI\TablePage;
use RoosterLMS\UI\TableQuery;

defined( 'ABSPATH' ) || exit;

final class CohortMembersTable extends AdminTable {

	public const ID = 'admin.cohort-members';

	private Cohort|false|null $cohort = null;

	private ?array $facets = null;

	private ?array $names = null;

	private ?array $cohorts = null;

	private array $placed = array();

	public function __construct( int $org = 0, int $cohort = 0 ) {
		if ( $org > 0 && $cohort > 0 ) {
			$this->context = array(
				'cohort' => $cohort,
				'org'    => $org,
			);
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
			'tab'    => OrgAssessments::TAB,
			'cohort' => $this->ctx( 'cohort' ),
		);
	}

	public function form_id(): string {
		return 'rooster-lms-cohort-members-' . $this->ctx( 'cohort' );
	}

	public function is_empty(): bool {
		return 0 === $this->facets()['all'];
	}

	private function words(): array {
		return UnitLabels::member_column( $this->ctx( 'org' ), Switcher::current() );
	}

	public function columns(): array {
		$level = $this->words()[0];
		return array(
			new Column( 'select', __( 'Select', 'rooster-lms' ), false, 'start', false, true, false, true ),
			new Column( 'name', __( 'Learner', 'rooster-lms' ), true, 'start', false ),
			new Column( 'job_role', __( 'Job role', 'rooster-lms' ) ),
			new Column( 'location', '' !== $level ? $level : __( 'Part of the organisation', 'rooster-lms' ) ),
			new Column( 'cohort', __( 'Cohort now', 'rooster-lms' ) ),
		);
	}

	public function filters(): array {
		$names = $this->names();
		$roles = array( '' => __( 'Any job role', 'rooster-lms' ) );
		foreach ( $names['job_roles'] as $id => $name ) {
			$roles[ (string) $id ] = $name;
		}
		$words = $this->words();
		$units = array( '' => $words[2] );
		foreach ( $names['units'] as $id => $label ) {
			$units[ (string) $id ] = $label;
		}
		return array(
			new Filter( 'job_role', __( 'Job role', 'rooster-lms' ), $roles ),
			new Filter( 'location', '' !== $words[0] ? $words[0] : __( 'Part of the organisation', 'rooster-lms' ), $units ),
			new Filter(
				'member',
				__( 'In this cohort', 'rooster-lms' ),
				array(
					''    => __( 'Everyone', 'rooster-lms' ),
					'in'  => __( 'In this cohort', 'rooster-lms' ),
					'out' => __( 'Not in this cohort', 'rooster-lms' ),
				)
			),
		);
	}

	public function local_filters(): array {
		return array(
			'job_role' => array(),
			'member'   => array(),
		);
	}

	public function filter_values( mixed $row ): array {
		$c = $this->cohort();
		if ( ! is_array( $row ) || null === $c ) {
			return array();
		}
		$role = (int) ( $row['job_role_id'] ?? 0 );
		return array(
			'job_role' => $role > 0 ? array( (string) $role ) : array(),
			'member'   => array( (int) ( $row['cohort_id'] ?? 0 ) === $c->id ? 'in' : 'out' ),
		);
	}

	public function search_label(): string {
		return __( 'Search learners', 'rooster-lms' );
	}

	public function default_order(): array {
		return array( 'name', 'asc' );
	}

	public function kind(): string {
		return 'list';
	}

	public function caption(): string {
		return __( 'Learners', 'rooster-lms' );
	}

	public function empty_text( bool $filtered ): string {
		return $filtered ? parent::empty_text( true ) : __( 'Nobody in this organisation has the course yet.', 'rooster-lms' );
	}

	public function table_class(): string {
		return 'rooster-lms-cohort-members';
	}

	private function cohort(): ?Cohort {
		if ( null === $this->cohort ) {
			$c            = Services::cohort_repo()->get( $this->ctx( 'cohort' ) );
			$this->cohort = null !== $c && $c->org_id === $this->ctx( 'org' ) && ! $c->is_programme() ? $c : false;
		}
		return false === $this->cohort ? null : $this->cohort;
	}

	public function can_view( int $user_id, array $context ): bool {
		$org    = (int) ( $context['org'] ?? 0 );
		$cohort = Services::cohort_repo()->get( (int) ( $context['cohort'] ?? 0 ) );
		return $org > 0 && self::user_can( $user_id, AdminModule::ORGS_CAP ) && null !== $cohort && $cohort->org_id === $org && ! $cohort->is_programme();
	}

	private function from(): SqlPart {
		global $wpdb;
		$c = $this->cohort();
		return SqlPart::of(
			'FROM %i g JOIN %i m ON m.org_id = g.org_id AND m.user_id = g.user_id AND m.left_at IS NULL LEFT JOIN %i pe ON pe.user_id = g.user_id LEFT JOIN %i u ON u.ID = g.user_id WHERE g.org_id = %d AND g.course_id = %d AND g.revoked_at IS NULL',
			Db::table( 'grants' ),
			Db::table( 'org_members' ),
			Db::table( 'people' ),
			$wpdb->users,
			$this->ctx( 'org' ),
			null === $c ? 0 : $c->course_id
		);
	}

	private function facets(): array {
		if ( null !== $this->facets ) {
			return $this->facets;
		}
		$this->facets = array(
			'all'       => 0,
			'job_roles' => array(),
			'units'     => array(),
		);
		if ( null === $this->cohort() ) {
			return $this->facets;
		}
		$sql = SqlPart::of( 'SELECT m.job_role_id AS job_role, m.location_id AS unit, COUNT(*) AS n ' )->add( $this->from() )->add( ' GROUP BY m.job_role_id, m.location_id' );
		if ( $this->multi() ) {
			$sql = SqlPart::of( 'SELECT 1 AS rl_kind, m.job_role_id AS job_role, 0 AS unit, COUNT(*) AS n ' )->add( $this->from() )->add( ' GROUP BY m.job_role_id UNION ALL SELECT 2, 0, t.rl_unit, COUNT(DISTINCT t.user_id) FROM ( ' )->add( Services::placement_repo()->unit_people_sql( $this->ctx( 'org' ), null ) )->add( ' ) t WHERE t.user_id IN ( SELECT g.user_id ' )->add( $this->from() )->add( ' ) GROUP BY t.rl_unit' );
		}
		foreach ( Db::rows( $sql ) as $row ) {
			$n    = (int) $row['n'];
			$role = (int) $row['job_role'];
			$unit = (int) $row['unit'];
			if ( 2 === (int) ( $row['rl_kind'] ?? 0 ) ) {
				if ( $unit > 0 ) {
					$this->facets['units'][ $unit ] = $n;
				}
				continue;
			}
			$this->facets['all'] += $n;
			if ( $role > 0 ) {
				$this->facets['job_roles'][ $role ] = ( $this->facets['job_roles'][ $role ] ?? 0 ) + $n;
			}
			if ( $unit > 0 ) {
				$this->facets['units'][ $unit ] = ( $this->facets['units'][ $unit ] ?? 0 ) + $n;
			}
		}
		return $this->facets;
	}

	private function names(): array {
		if ( null !== $this->names ) {
			return $this->names;
		}
		$facets      = $this->facets();
		$this->names = array(
			'job_roles' => array() === $facets['job_roles'] ? array() : Services::job_role_repo()->names( array_keys( $facets['job_roles'] ), Names::display_language() ),
			'units'     => array() === $facets['units'] ? array() : Services::org_unit_repo()->path_labels( array_keys( $facets['units'] ), Names::display_language() ),
		);
		return $this->names;
	}

	public function page( TableQuery $q ): TablePage {
		$c = $this->cohort();
		if ( null === $c || $this->is_empty() ) {
			return new TablePage( array(), 0 );
		}
		global $wpdb;
		$from = $this->from();
		$role = (int) $q->filter( 'job_role' );
		if ( $role > 0 ) {
			$from = $from->add( SqlPart::of( ' AND m.job_role_id = %d', $role ) );
		}
		$unit = (int) $q->filter( 'location' );
		if ( $unit > 0 ) {
			$from = $from->add( Branch::where_units( $this->ctx( 'org' ), 'm', null, array( $unit ), $this->multi() ) );
		}
		$member = (string) $q->filter( 'member' );
		if ( 'in' === $member ) {
			$from = $from->add( SqlPart::of( ' AND g.cohort_id = %d', $c->id ) );
		} elseif ( 'out' === $member ) {
			$from = $from->add( SqlPart::of( ' AND g.cohort_id <> %d', $c->id ) );
		}
		if ( '' !== $q->search ) {
			$from = $from->add( SqlPart::of( ' AND ( pe.name_key LIKE %s OR u.user_email LIKE %s )', '% ' . $wpdb->esc_like( Fold::fold( $q->search ) ) . '%', '%' . $wpdb->esc_like( $q->search ) . '%' ) );
		}
		$dir = 'desc' === $q->order ? 'DESC' : 'ASC';
		$rows  = Db::rows( SqlPart::of( 'SELECT g.user_id, g.cohort_id, m.job_role_id, m.location_id, u.display_name AS rl_name ' )->add( $from )->add( ' ORDER BY pe.name_key ' . $dir . ', g.user_id ' . $dir )->add( SqlPart::of( ' LIMIT %d OFFSET %d', $q->per_page, $q->offset() ) ) );
		$all   = $this->facets()['all'];
		$total = $q->filtered() ? $this->counted( $q, count( $rows ), static fn(): int => (int) Db::value( SqlPart::of( 'SELECT COUNT(*) ' )->add( $from ) ) ) : $all;
		$this->placed = $this->multi() && array() !== $rows ? Services::placement_repo()->for_members( $this->ctx( 'org' ), array_map( static fn( array $r ): int => (int) $r['user_id'], $rows ), null ) : array();
		$this->names();
		if ( null === $this->cohorts ) {
			$this->cohorts = array();
			foreach ( Services::cohort_repo()->for_org( $c->org_id, $c->course_id, true ) as $other ) {
				$this->cohorts[ $other->id ] = $other->name;
			}
		}
		return new TablePage( $rows, $total );
	}

	public function row( mixed $row ): string {
		if ( ! is_array( $row ) ) {
			return '';
		}
		$user = (int) $row['user_id'];
		/* translators: %d: user ID. */
		$name  = null === $row['rl_name'] ? sprintf( __( 'Deleted user #%d', 'rooster-lms' ), $user ) : (string) $row['rl_name'];
		$in    = (int) $row['cohort_id'];
		$names = $this->names();
		return sprintf(
			'<tr data-user="%1$d"><td><input type="checkbox" form="%2$s" name="users[]" value="%1$d" aria-label="%3$s" /></td><td>%4$s</td><td>%5$s</td><td>%6$s</td><td>%7$s</td></tr>',
			$user,
			esc_attr( $this->form_id() ),
			/* translators: %s: learner name. */
			esc_attr( sprintf( __( 'Select %s', 'rooster-lms' ), $name ) ),
			esc_html( $name ),
			esc_html( $names['job_roles'][ (int) $row['job_role_id'] ] ?? '—' ),
			esc_html( $this->unit_cell( $user, (int) $row['location_id'], $names['units'] ) ),
			esc_html( 0 === $in ? '—' : ( $this->cohorts[ $in ] ?? '#' . $in ) )
		);
	}

	private function multi(): bool {
		return true === Services::org_repo()->get( $this->ctx( 'org' ) )?->settings->multi_unit;
	}

	private function unit_cell( int $user, int $unit, array $paths ): string {
		if ( ! isset( $this->placed[ $user ] ) ) {
			return $paths[ $unit ] ?? '—';
		}
		$labels = array();
		foreach ( $this->placed[ $user ]['units'] as $placed ) {
			$labels[] = $paths[ (int) $placed['unit'] ] ?? '#' . (int) $placed['unit'];
		}
		return array() === $labels ? '—' : implode( ', ', $labels );
	}
}

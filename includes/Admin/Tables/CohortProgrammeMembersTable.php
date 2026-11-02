<?php

namespace RoosterLMS\Admin\Tables;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\OrgAssessments;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Fold;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Orgs\Cohort;
use RoosterLMS\Orgs\MemberRole;
use RoosterLMS\Orgs\Branch;
use RoosterLMS\Orgs\UnitLabels;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\Filter;
use RoosterLMS\UI\TablePage;
use RoosterLMS\UI\TableQuery;

defined( 'ABSPATH' ) || exit;

final class CohortProgrammeMembersTable extends AdminTable {

	public const ID = 'admin.cohort-programme-members';

	private Cohort|false|null $cohort = null;

	private ?array $facets = null;

	private ?array $paths = null;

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
		return 'rooster-lms-cohort-programme-' . $this->ctx( 'cohort' );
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
			new Column( 'unit', '' !== $level ? $level : __( 'Part of the organisation', 'rooster-lms' ) ),
			new Column( 'member', __( 'In this cohort', 'rooster-lms' ) ),
		);
	}

	public function filters(): array {
		$words = $this->words();
		$units = array( '' => $words[2] );
		foreach ( $this->paths() as $id => $label ) {
			$units[ (string) $id ] = $label;
		}
		return array(
			new Filter(
				'member',
				__( 'In this cohort', 'rooster-lms' ),
				array(
					''    => __( 'Everyone', 'rooster-lms' ),
					'in'  => __( 'In this cohort', 'rooster-lms' ),
					'out' => __( 'Not in this cohort', 'rooster-lms' ),
				)
			),
			new Filter( 'unit', '' !== $words[0] ? $words[0] : __( 'Part of the organisation', 'rooster-lms' ), $units ),
		);
	}

	public function local_filters(): array {
		return array( 'member' => array() );
	}

	public function filter_values( mixed $row ): array {
		if ( ! is_array( $row ) ) {
			return array();
		}
		return array( 'member' => array( null !== ( $row['joined_at'] ?? null ) && null === ( $row['left_at'] ?? null ) ? 'in' : 'out' ) );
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
		return __( 'Members', 'rooster-lms' );
	}

	public function empty_text( bool $filtered ): string {
		return $filtered ? parent::empty_text( true ) : __( 'This organisation has no learners yet.', 'rooster-lms' );
	}

	public function table_class(): string {
		return 'rooster-lms-cohort-members';
	}

	private function cohort(): ?Cohort {
		if ( null === $this->cohort ) {
			$c            = Services::cohort_repo()->get( $this->ctx( 'cohort' ) );
			$this->cohort = null !== $c && $c->org_id === $this->ctx( 'org' ) && $c->is_programme() ? $c : false;
		}
		return false === $this->cohort ? null : $this->cohort;
	}

	public function can_view( int $user_id, array $context ): bool {
		$org    = (int) ( $context['org'] ?? 0 );
		$cohort = Services::cohort_repo()->get( (int) ( $context['cohort'] ?? 0 ) );
		return $org > 0 && self::user_can( $user_id, AdminModule::ORGS_CAP ) && null !== $cohort && $cohort->org_id === $org && $cohort->is_programme();
	}

	private function from(): SqlPart {
		global $wpdb;
		return SqlPart::of(
			'FROM %i m LEFT JOIN %i cm ON cm.cohort_id = %d AND cm.user_id = m.user_id LEFT JOIN %i pe ON pe.user_id = m.user_id LEFT JOIN %i u ON u.ID = m.user_id WHERE m.org_id = %d AND m.left_at IS NULL AND ( m.roles & %d ) <> 0',
			Db::table( 'org_members' ),
			Db::table( 'cohort_members' ),
			$this->ctx( 'cohort' ),
			Db::table( 'people' ),
			$wpdb->users,
			$this->ctx( 'org' ),
			MemberRole::LEARNER->value
		);
	}

	private function facets(): array {
		if ( null !== $this->facets ) {
			return $this->facets;
		}
		$this->facets = array(
			'all'   => 0,
			'units' => array(),
		);
		if ( null === $this->cohort() ) {
			return $this->facets;
		}
		$sql = SqlPart::of( 'SELECT m.location_id AS unit, COUNT(*) AS n ' )->add( $this->from() )->add( ' GROUP BY m.location_id' );
		if ( $this->multi() ) {
			$sql = SqlPart::of( 'SELECT 1 AS rl_kind, 0 AS unit, COUNT(*) AS n ' )->add( $this->from() )->add( ' UNION ALL SELECT 2, t.rl_unit, COUNT(DISTINCT t.user_id) FROM ( ' )->add( Services::placement_repo()->unit_people_sql( $this->ctx( 'org' ), null, MemberRole::LEARNER->value ) )->add( ' ) t WHERE t.user_id IN ( SELECT m.user_id ' )->add( $this->from() )->add( ' ) GROUP BY t.rl_unit' );
		}
		foreach ( Db::rows( $sql ) as $row ) {
			if ( 1 === (int) ( $row['rl_kind'] ?? 0 ) ) {
				$this->facets['all'] += (int) $row['n'];
				continue;
			}
			if ( ! isset( $row['rl_kind'] ) ) {
				$this->facets['all'] += (int) $row['n'];
			}
			if ( (int) $row['unit'] > 0 ) {
				$this->facets['units'][ (int) $row['unit'] ] = (int) $row['n'];
			}
		}
		return $this->facets;
	}

	private function paths(): array {
		if ( null === $this->paths ) {
			$units       = array_keys( $this->facets()['units'] );
			$this->paths = array() === $units ? array() : Services::org_unit_repo()->path_labels( $units, Switcher::current() );
		}
		return $this->paths;
	}

	public function page( TableQuery $q ): TablePage {
		if ( null === $this->cohort() || $this->is_empty() ) {
			return new TablePage( array(), 0 );
		}
		global $wpdb;
		$from   = $this->from();
		$member = (string) $q->filter( 'member' );
		if ( 'in' === $member ) {
			$from = $from->add( ' AND cm.joined_at IS NOT NULL AND cm.left_at IS NULL' );
		} elseif ( 'out' === $member ) {
			$from = $from->add( ' AND ( cm.joined_at IS NULL OR cm.left_at IS NOT NULL )' );
		}
		$unit = (int) $q->filter( 'unit' );
		if ( $unit > 0 ) {
			$from = $from->add( Branch::where_units( $this->ctx( 'org' ), 'm', null, array( $unit ), $this->multi() ) );
		}
		if ( '' !== $q->search ) {
			$from = $from->add( SqlPart::of( ' AND ( pe.name_key LIKE %s OR u.user_email LIKE %s )', '% ' . $wpdb->esc_like( Fold::fold( $q->search ) ) . '%', '%' . $wpdb->esc_like( $q->search ) . '%' ) );
		}
		$dir = 'desc' === $q->order ? 'DESC' : 'ASC';
		$rows  = Db::rows( SqlPart::of( 'SELECT m.user_id, m.location_id, cm.joined_at, cm.left_at, u.display_name AS rl_name ' )->add( $from )->add( ' ORDER BY pe.name_key ' . $dir . ', m.user_id ' . $dir )->add( SqlPart::of( ' LIMIT %d OFFSET %d', $q->per_page, $q->offset() ) ) );
		$total = $q->filtered() ? $this->counted( $q, count( $rows ), static fn(): int => (int) Db::value( SqlPart::of( 'SELECT COUNT(*) ' )->add( $from ) ) ) : $this->facets()['all'];
		$this->placed = $this->multi() && array() !== $rows ? Services::placement_repo()->for_members( $this->ctx( 'org' ), array_map( static fn( array $r ): int => (int) $r['user_id'], $rows ), null ) : array();
		$this->paths();
		return new TablePage( $rows, $total );
	}

	public function row( mixed $row ): string {
		if ( ! is_array( $row ) ) {
			return '';
		}
		$user = (int) $row['user_id'];
		/* translators: %d: user ID. */
		$name  = null === $row['rl_name'] ? sprintf( __( 'Deleted user #%d', 'rooster-lms' ), $user ) : (string) $row['rl_name'];
		$in    = null !== $row['joined_at'] && null === $row['left_at'];
		$paths = $this->paths();
		return sprintf(
			'<tr data-user="%1$d"><td><input type="checkbox" form="%2$s" name="users[]" value="%1$d" aria-label="%3$s" /></td><td>%4$s</td><td>%5$s</td><td>%6$s</td></tr>',
			$user,
			esc_attr( $this->form_id() ),
			/* translators: %s: learner name. */
			esc_attr( sprintf( __( 'Select %s', 'rooster-lms' ), $name ) ),
			esc_html( $name ),
			esc_html( $this->unit_cell( $user, (int) $row['location_id'], $paths ) ),
			esc_html( $in ? __( 'Member', 'rooster-lms' ) : ( null !== $row['left_at'] ? __( 'Left', 'rooster-lms' ) : '—' ) )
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

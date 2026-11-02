<?php

namespace RoosterLMS\Import\LearnDash\Steps;

use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LearnDash\LdSite;
use RoosterLMS\Import\LearnDash\LdStep;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\Lms\LmsWrite;
use RoosterLMS\Import\Lms\RawReader;
use RoosterLMS\Import\OrgStructure;
use RoosterLMS\Import\MasterStudy\Steps\OrgsStep as MsOrgs;
use RoosterLMS\Orgs\MemberRole;
use RoosterLMS\Orgs\RoleAssignment;

defined( 'ABSPATH' ) || exit;

final class GroupsStep extends LdStep {

	public function key(): string {
		return 'groups';
	}

	protected function source_type(): string {
		return 'group';
	}

	protected function object_type(): ImportObject {
		return ImportObject::ORG;
	}

	protected function atomic(): bool {
		return false;
	}

	protected function read( ImportContext $c, string $after, int $limit ): array {
		$site   = $this->site( $c );
		$groups = $site->groups_all( $c->options );
		$depth  = array();
		foreach ( array_keys( $groups ) as $gid ) {
			$d   = 0;
			$cur = $gid;
			while ( $d < 50 && isset( $groups[ $cur ] ) && (int) $groups[ $cur ]['parent'] > 0 && isset( $groups[ (int) $groups[ $cur ]['parent'] ] ) ) {
				$cur = (int) $groups[ $cur ]['parent'];
				++$d;
			}
			$depth[ $gid ] = $d;
		}
		$nested = array();
		foreach ( $groups as $g ) {
			$nested[ (int) $g['parent'] ] = true;
		}
		$order = array_keys( $groups );
		usort( $order, static fn( int $a, int $b ): int => array( $depth[ $a ], $a ) <=> array( $depth[ $b ], $b ) );
		$page     = self::page_of( array_flip( $order ), $after, $limit );
		$settings = LdSite::settings( array_keys( $page ), LdSite::GROUP );
		$members  = $site->group_members( 'users' );
		$leaders  = $site->group_members( 'leaders' );
		$courses  = $site->group_courses();
		$out      = array();
		foreach ( array_keys( $page ) as $gid ) {
			$g           = $groups[ $gid ];
			$s           = $settings[ $gid ] ?? array();
			$parent      = isset( $groups[ (int) $g['parent'] ] ) ? (int) $g['parent'] : 0;
			$out[ $gid ] = array(
				'title'   => '' !== trim( (string) $g['title'] ) ? (string) $g['title'] : 'Group ' . $gid,
				'parent'  => $parent,
				'root'    => LdSite::root_of( (int) $gid, $groups ),
				'members' => $members[ $gid ] ?? array(),
				'leaders' => $leaders[ $gid ] ?? array(),
				'courses' => $courses[ $gid ] ?? array(),
				'seats'   => RawReader::int( $s['group_seats_limit'] ?? ( $s['seats_limit'] ?? 0 ) ),
				'start'   => LdSite::date( $s['group_start_date'] ?? '' ),
				'end'     => LdSite::date( $s['group_end_date'] ?? '' ),
				'created' => (string) $g['date_gmt'],
				'cert'    => RawReader::int( $s['certificate'] ?? 0 ),
			);
			if ( 0 === $parent ) {
				$out[ $gid ]['units']     = isset( $nested[ (int) $gid ] );
				$out[ $gid ]['structure'] = OrgStructure::choose( $c->options, isset( $nested[ (int) $gid ] ) );
			}
		}
		return $out;
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		if ( (int) $data['cert'] > 0 ) {
			$this->finding( $c, 'group_certificate', ImportObject::POST, (int) $key );
		}
		$map     = $this->site( $c )->course_map( $c->options );
		$courses = array();
		foreach ( (array) $data['courses'] as $post ) {
			if ( isset( $map[ (int) $post ] ) ) {
				$courses[ (int) $post ] = (int) $map[ (int) $post ];
			}
		}
		if ( 'cohorts' === $this->option( $c, 'groups_as' ) ) {
			return $this->cohorts( $c, $key, $data, $courses );
		}
		if ( 0 === (int) $data['parent'] ) {
			$org  = null !== $entry && null !== Services::org_repo()->get( $entry->object_id ) ? $entry->object_id : 0;
			if ( $org <= 0 ) {
				$org = $this->new_org( $c, (string) $data['title'], 'ld-group-' . $key, ! empty( $data['units'] ) );
				self::put( $c, 'group', $key, ImportObject::ORG, $org );
			}
			OrgStructure::settle( $c, $org, ! empty( $data['units'] ), $entry->run_id ?? $c->run->id );
			$unit = 0;
			if ( (int) $data['seats'] > 0 ) {
				$o = Services::org_repo()->get( $org );
				Services::orgs()->set_details( $org, (int) $data['seats'], (string) ( $o->timezone ?? '' ), (string) ( $o->lang ?? '' ), $c->actor );
			}
			$write = new LmsWrite( ImportObject::ORG, $org );
		} else {
			$org = (int) ( self::entry( $c, 'group', (string) $data['root'] )->object_id ?? 0 );
			if ( $org <= 0 || null === Services::org_repo()->get( $org ) ) {
				$this->finding( $c, 'group_parent_missing', ImportObject::POST, (int) $key );
				return null;
			}
			$parent_unit = (int) ( self::entry( $c, 'gunit', (string) $data['parent'] )->object_id ?? 0 );
			$parent_unit = $parent_unit > 0 ? $parent_unit : (int) ( Services::org_unit_repo()->root( $org )->id ?? 0 );
			$unit        = (int) ( self::entry( $c, 'gunit', $key )->object_id ?? 0 );
			if ( $unit <= 0 || null === Services::org_unit_repo()->get( $unit ) ) {
				$unit = Services::org_units()->create( $org, $parent_unit, (string) $data['title'], $c->actor, '', (int) $data['seats'] > 0 ? (int) $data['seats'] : null )->id;
				self::put( $c, 'gunit', $key, ImportObject::ORG_UNIT, $unit );
			}
			$write = null;
		}
		$this->people( $c, $key, $org, $unit, (array) $data['members'], (array) $data['leaders'] );
		$active = array();
		foreach ( Services::course_repo()->get_many( array_values( $courses ) ) as $id => $course ) {
			if ( $course->is_active() ) {
				$active[] = (int) $id;
			}
		}
		if ( array() !== $active ) {
			Services::catalogue()->add( $org, $active, $c->actor );
		}
		if ( count( $active ) < count( $courses ) ) {
			$this->finding( $c, 'group_course_inactive', ImportObject::ORG, $org, array( 'count' => count( $courses ) - count( $active ) ) );
		}
		return $write ?? new LmsWrite( ImportObject::ORG_UNIT, $unit );
	}

	private function new_org( ImportContext $c, string $name, string $external, bool $units ): int {
		$org = Services::orgs()->create( $name, '', $c->actor, $external, 0, '', OrgStructure::base( $units ) )->id;
		try {
			Services::orgs()->update_settings(
				$org,
				array(
					'multi_org'  => true,
					'multi_unit' => true,
				),
				$c->actor
			);
		} catch ( DomainError $e ) {
			$this->finding( $c, 'org_settings', ImportObject::ORG, $org, array( 'code' => $e->error->value ) );
		}
		return $org;
	}

	private function people( ImportContext $c, string $gid, int $org, int $unit, array $members, array $leaders ): void {
		$exists  = RawReader::existing_users( array_merge( $members, $leaders ) );
		$refused = 0;
		$roles   = array();
		foreach ( $members as $user ) {
			$roles[ (int) $user ] = MemberRole::LEARNER->value;
		}
		foreach ( $leaders as $user ) {
			$roles[ (int) $user ] = ( $roles[ (int) $user ] ?? 0 ) | ( 0 === $unit ? MemberRole::MANAGER->value : 0 );
		}
		foreach ( $roles as $user => $bits ) {
			if ( ! isset( $exists[ $user ] ) ) {
				continue;
			}
			try {
				$current = Services::member_repo()->get( $org, $user );
				$have    = null !== $current && $current->is_current() ? (int) $current->roles : 0;
				$bits    = 0 === $bits && 0 === $have ? MemberRole::LEARNER->value : $bits;
				if ( ( $have | $bits ) !== $have ) {
					Services::members()->add( $org, $user, $have | $bits, $c->actor );
				}
				self::put( $c, 'member', $org . ':' . $user, ImportObject::MEMBER, $user );
				if ( $unit > 0 && in_array( $user, array_map( 'intval', $members ), true ) ) {
					Services::placements()->add( $org, $user, $unit, $c->actor );
				}
			} catch ( DomainError $e ) {
				$refused += 'duplicate' === ( $e->data['reason'] ?? '' ) ? 0 : 1;
			}
		}
		if ( $unit > 0 ) {
			foreach ( $leaders as $user ) {
				if ( ! isset( $exists[ (int) $user ] ) ) {
					continue;
				}
				try {
					Services::role_assignments()->assign( $org, (int) $user, $unit, MemberRole::MANAGER->value & RoleAssignment::ROLES, $c->actor );
					self::put( $c, 'leader', $gid . ':' . (int) $user, ImportObject::MEMBER, (int) $user );
				} catch ( DomainError $e ) {
					++$refused;
				}
			}
		}
		if ( $refused > 0 ) {
			$this->finding( $c, 'group_member_refused', ImportObject::ORG, $org, array( 'count' => $refused ) );
		}
		$missing = count( array_diff( array_map( 'intval', array_merge( $members, $leaders ) ), array_keys( $exists ) ) );
		if ( $missing > 0 ) {
			$this->finding( $c, 'group_member_deleted_user', ImportObject::ORG, $org, array( 'count' => $missing ) );
		}
	}

	private function cohorts( ImportContext $c, string $key, array $data, array $courses ): ?LmsWrite {
		$org = (int) ( self::entry( $c, 'gorg', 'cohorts' )->object_id ?? 0 );
		if ( $org <= 0 || null === Services::org_repo()->get( $org ) ) {
			$org = $this->new_org( $c, __( 'LearnDash groups', 'rooster-lms' ), 'ld-groups', false );
			self::put( $c, 'gorg', 'cohorts', ImportObject::ORG, $org );
			OrgStructure::settle( $c, $org, false, $c->run->id );
		}
		$this->people( $c, $key, $org, 0, (array) $data['members'], array() );
		$active = array();
		foreach ( Services::course_repo()->get_many( array_values( $courses ) ) as $id => $course ) {
			if ( $course->is_active() ) {
				$active[] = (int) $id;
			}
		}
		if ( array() !== $active ) {
			Services::catalogue()->add( $org, $active, $c->actor );
		}
		$starts = $data['start'] ?? ( '' !== $data['created'] && '0000-00-00 00:00:00' !== $data['created'] ? $data['created'] : null );
		$ends   = $data['end'];
		if ( null === $starts ) {
			$this->finding( $c, 'cohort_no_start', ImportObject::POST, (int) $key );
			return null;
		}
		if ( null === $ends ) {
			$ends = '2099-12-31 23:59:59';
			$this->finding( $c, 'cohort_open_end', ImportObject::POST, (int) $key );
		}
		$first = 0;
		foreach ( $courses as $post => $course ) {
			if ( ! in_array( $course, $active, true ) ) {
				continue;
			}
			$ckey   = $key . ':' . $post;
			$cohort = (int) ( self::entry( $c, 'gcohort', $ckey )->object_id ?? 0 );
			if ( $cohort <= 0 || null === Services::cohort_repo()->get( $cohort ) ) {
				try {
					$cohort = Services::cohorts()->create( $org, $course, (string) $data['title'], (string) $starts, (string) $ends, $c->actor )->id;
					self::put( $c, 'gcohort', $ckey, ImportObject::COHORT, $cohort );
				} catch ( DomainError $e ) {
					$this->finding( $c, 'cohort_refused', ImportObject::POST, (int) $key, array( 'code' => $e->error->value ) );
					continue;
				}
			}
			$first = 0 === $first ? $cohort : $first;
		}
		return new LmsWrite( ImportObject::COHORT, $first > 0 ? $first : $org );
	}

	protected function undo_phases( ImportContext $c ): array {
		$forget = static fn( array $entries ): array => array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries );
		$orgs   = fn( string $type ): callable => fn( array $cur, float $deadline ): ?array => $this->walk( $c, ImportObject::ORG, $type, $cur, $deadline, static fn( array $entries ): array => MsOrgs::delete_orgs( $entries, (int) ( $c->options['undo_run'] ?? 0 ), (int) ( $c->options['undo_actor'] ?? 0 ) ), 10 );
		return array(
			fn( array $cur, float $deadline ): ?array => $this->walk( $c, ImportObject::MEMBER, null, $cur, $deadline, $forget, 1000 ),
			fn( array $cur, float $deadline ): ?array => $this->walk( $c, ImportObject::COHORT, null, $cur, $deadline, $forget, 1000 ),
			fn( array $cur, float $deadline ): ?array => $this->walk( $c, ImportObject::ORG_UNIT, null, $cur, $deadline, $forget, 1000 ),
			$orgs( 'group' ),
			$orgs( 'gorg' ),
			fn( array $cur, float $deadline ): ?array => $this->walk( $c, ImportObject::ORG, OrgStructure::SOURCE_TYPE, $cur, $deadline, $forget, 1000 ),
		);
	}
}

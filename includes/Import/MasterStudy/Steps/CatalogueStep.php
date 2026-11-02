<?php

namespace RoosterLMS\Import\MasterStudy\Steps;

use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\MasterStudy\Group;
use RoosterLMS\Import\MasterStudy\LmsRm;
use RoosterLMS\Import\MasterStudy\Schema;
use RoosterLMS\Import\MasterStudy\Site;
use RoosterLMS\Import\StepCount;

defined( 'ABSPATH' ) || exit;

final class CatalogueStep extends BaseStep {

	public function key(): string {
		return 'catalogue';
	}

	private function catalogue( Group $hotel ): array {
		if ( ! $this->site->has( Schema::USER_COURSES ) ) {
			return array(
				'courses'  => array(),
				'unmapped' => 0,
			);
		}
		$posts   = LmsRm::purchased_courses( $hotel->ids(), array( Schema::COURSE, PostTypes::COURSE ) );
		$map     = Site::objects_of( ObjectType::COURSE, array_keys( $posts ) );
		$courses = array();
		$miss    = 0;
		foreach ( $posts as $post_id => $owner_rows ) {
			$course = $map[ $post_id ] ?? 0;
			if ( $course <= 0 ) {
				++$miss;
				continue;
			}
			$courses[ $course ] = isset( $courses[ $course ] ) ? ( $courses[ $course ] && $owner_rows > 0 ) : $owner_rows > 0;
		}
		ksort( $courses );
		return array(
			'courses'  => $courses,
			'unmapped' => $miss,
		);
	}

	public function count( ImportContext $c ): StepCount {
		$out    = array(
			'courses'    => 0,
			'owner_only' => 0,
			'unmapped'   => 0,
		);
		$groups = $this->site->hotels();
		foreach ( $groups as $hotel ) {
			if ( ! $this->site->has( Schema::USER_COURSES ) ) {
				break;
			}
			$posts              = LmsRm::purchased_courses( $hotel->ids(), array( Schema::COURSE, PostTypes::COURSE ) );
			$out['courses']    += count( $posts );
			$out['owner_only'] += count( array_filter( $posts ) );
		}
		return new StepCount( count( $groups ), $out );
	}

	public function batch( ImportContext $c, string $after, int $limit, float $deadline ): ?string {
		if ( $c->dry_run ) {
			return null;
		}
		$page = Site::page( $this->site->hotels(), $after, min( $limit, 10 ) );
		if ( array() === $page ) {
			return null;
		}
		$sum  = array();
		$last = null;
		foreach ( $page as $hotel ) {
			if ( null !== $last && ! self::in_time( $deadline ) ) {
				break;
			}
			$last   = $hotel->home;
			$org_id = $this->site->orgs_of( array( $hotel->home ) )[ $hotel->home ] ?? 0;
			if ( $org_id <= 0 ) {
				continue;
			}
			$cat = $this->catalogue( $hotel );
			if ( $cat['unmapped'] > 0 ) {
				$this->finding( $c, 'catalogue_course_unmapped', ImportObject::ORG, $org_id, array( 'count' => $cat['unmapped'] ) );
			}
			$keys    = array_map( static fn( int $course ): string => $org_id . ':' . $course, array_keys( $cat['courses'] ) );
			$entries = $this->entries( 'catalogue', $keys );
			$add     = array();
			foreach ( array_keys( $cat['courses'] ) as $course ) {
				$course_row = Services::course_repo()->get( $course );
				if ( null === $course_row || ! $course_row->is_active() ) {
					$this->finding( $c, 'catalogue_course_inactive', ImportObject::COURSE, $course, array( 'org' => $org_id ) );
					continue;
				}
				$add[] = $course;
			}
			try {
				$added = Services::catalogue()->add( $org_id, $add, $c->actor );
			} catch ( DomainError $e ) {
				$this->finding( $c, 'catalogue_refused', ImportObject::ORG, $org_id, array( 'code' => $e->error->value ) );
				continue;
			}
			Transaction::run(
				static function () use ( $c, $org_id, $add, $cat ): void {
					foreach ( $add as $course ) {
						$c->ledger->put( 'catalogue', $org_id . ':' . $course, ImportObject::CATALOGUE, $course, $cat['courses'][ $course ] ? 'owner' : 'rows', LedgerMode::COPIED, null, $c->run->id );
					}
				}
			);
			$sum['added']      = ( $sum['added'] ?? 0 ) + $added;
			$sum['unchanged']  = ( $sum['unchanged'] ?? 0 ) + count( array_intersect_key( $entries, array_flip( $keys ) ) );
			$sum['owner_only'] = ( $sum['owner_only'] ?? 0 ) + count( array_filter( $cat['courses'] ) );
		}
		$this->totals( $c, $sum );
		return null === $last ? null : (string) $last;
	}

	public function undo( ImportContext $c, array $cursor, float $deadline ): ?array {
		return $this->walk( $c, ImportObject::CATALOGUE, $cursor, $deadline, static fn( array $entries ): array => array_map( static fn( $e ): int => $e->object_id, $entries ), 500 );
	}
}

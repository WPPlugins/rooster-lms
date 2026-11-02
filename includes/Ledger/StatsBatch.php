<?php

namespace RoosterLMS\Ledger;

defined( 'ABSPATH' ) || exit;

final class StatsBatch {

	private array $courses = array();

	private array $orgs = array();

	private array $people = array();

	public function __construct( private readonly Stats $stats ) {}

	public function course( int $course_id, int $learners, int $in_progress, int $completions ): void {
		$c                           = $this->courses[ $course_id ] ?? array( 0, 0, 0 );
		$this->courses[ $course_id ] = array( $c[0] + $learners, $c[1] + $in_progress, $c[2] + $completions );
	}

	public function org( array $org_ids, int $course_id, int $assigned, int $not_started, int $in_progress, int $completed, int $user_id = 0 ): void {
		foreach ( $org_ids as $org_id ) {
			$org_id = (int) $org_id;
			if ( $org_id <= 0 ) {
				continue;
			}
			if ( $user_id > 0 ) {
				$this->people[] = array( $org_id, $user_id, $course_id, $assigned, $not_started, $in_progress, $completed );
			}
			$key                = $org_id . ':' . $course_id;
			$o                  = $this->orgs[ $key ] ?? array( $org_id, $course_id, 0, 0, 0, 0 );
			$this->orgs[ $key ] = array( $org_id, $course_id, $o[2] + $assigned, $o[3] + $not_started, $o[4] + $in_progress, $o[5] + $completed );
		}
	}

	public function apply(): void {
		ksort( $this->courses );
		$up = array();
		foreach ( $this->courses as $course_id => $d ) {
			if ( 0 === $d[0] && 0 === $d[1] && 0 === $d[2] ) {
				continue;
			}
			if ( $d[0] >= 0 && $d[1] >= 0 && $d[2] >= 0 ) {
				$up[] = array( $course_id, $d[0], $d[1], $d[2] );
				continue;
			}
			$this->stats->course_rows( $up );
			$up = array();
			$this->stats->course( $course_id, $d[0], $d[1], $d[2] );
		}
		$this->stats->course_rows( $up );
		$orgs = array_values( $this->orgs );
		usort( $orgs, static fn( array $a, array $b ): int => array( $a[0], $a[1] ) <=> array( $b[0], $b[1] ) );
		$up = array();
		foreach ( $orgs as $o ) {
			if ( 0 === $o[2] && 0 === $o[3] && 0 === $o[4] && 0 === $o[5] ) {
				continue;
			}
			if ( $o[2] >= 0 && $o[3] >= 0 && $o[4] >= 0 && $o[5] >= 0 ) {
				$up[] = $o;
				continue;
			}
			$this->stats->org_rows( $up );
			$up = array();
			$this->stats->org( array( $o[0] ), $o[1], $o[2], $o[3], $o[4], $o[5] );
		}
		$this->stats->org_rows( $up );
		UnitStats::people( $this->people );
		$this->courses = array();
		$this->orgs    = array();
		$this->people  = array();
	}
}

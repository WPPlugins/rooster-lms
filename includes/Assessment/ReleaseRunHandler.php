<?php

namespace RoosterLMS\Assessment;

use RoosterLMS\Core\Clock;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\Jobs\Run;
use RoosterLMS\Jobs\RunHandler;
use RoosterLMS\Jobs\RunStatus;

defined( 'ABSPATH' ) || exit;

final class ReleaseRunHandler implements RunHandler {

	public const BATCH = 50;

	public function __construct( private readonly string $kind = 'release' ) {}

	public function kind(): string {
		return $this->kind;
	}

	public function batch( Run $run, array $cursor, float $deadline ): ?array {
		$item_id   = (int) ( $run->options['item_id'] ?? 0 );
		$org_id    = (int) ( $run->options['org_id'] ?? 0 );
		$cohort_id = (int) ( $run->options['cohort_id'] ?? 0 );
		if ( 'release' === $this->kind && $run->dry_run ) {
			Services::runs()->add_totals( $run->id, Services::releases()->totals( $item_id, $org_id, $cohort_id ) );
			return null;
		}
		global $wpdb;
		$after = (int) ( $cursor['after'] ?? 0 );
		$where = 'release' === $this->kind ? ReleaseService::scope_sql( $item_id, $org_id, $cohort_id ) : ReleaseService::scope_sql( 0, 0, 0 );
		$ids   = array_map( 'intval', Db::col( SqlPart::of( 'SELECT id FROM %i WHERE ', Db::table( 'attempts' ) )->add( $where )->add( SqlPart::of( ' AND release_at <= %s AND id > %d ORDER BY id LIMIT %d /* outside-tx */', Clock::now(), $after, self::BATCH ) ) ) );
		if ( array() === $ids ) {
			return null;
		}
		$actor    = $run->actor();
		$released = 0;
		$last     = $after;
		foreach ( $ids as $id ) {
			if ( microtime( true ) >= $deadline && $last > $after ) {
				break;
			}
			if ( Services::releases()->release_one( $id, $actor, $run->id ) ) {
				++$released;
			}
			$last = $id;
			Services::reset();
		}
		Services::runs()->add_totals(
			$run->id,
			array(
				'released' => $released,
				'seen'     => count( array_filter( $ids, static fn( int $id ): bool => $id <= $last ) ),
			)
		);
		return array( 'after' => $last );
	}

	public function finish( Run $run, RunStatus $status ): void {
		unset( $run, $status );
	}
}

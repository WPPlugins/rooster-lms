<?php

namespace RoosterLMS\Orgs;

use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Authorize;
use RoosterLMS\Domain\Services;
use RoosterLMS\Jobs\CallbackHandler;
use RoosterLMS\Jobs\Run;

defined( 'ABSPATH' ) || exit;

final class OfferingRoster {

	public const RUN_KIND = 'offering_roster';

	private const BATCH = 50;

	public static function queue( Offering $offering, array $user_ids, Actor $actor, bool $move = false ): Run {
		Authorize::org_write( $actor, $offering->org_id );
		$run = Services::runs()->create(
			self::RUN_KIND,
			array(
				'offering' => $offering->id,
				'user_ids' => array_values( array_unique( array_filter( array_map( 'intval', $user_ids ), static fn( int $id ): bool => $id > 0 ) ) ),
				'move'     => $move,
			),
			$actor
		);
		Services::runs()->enqueue( $run->id );
		return $run;
	}

	public static function handler(): CallbackHandler {
		return new CallbackHandler(
			self::RUN_KIND,
			static function ( Run $run, array $cursor, float $deadline ): ?array {
				unset( $deadline );
				$ids = array_values( array_map( 'intval', (array) ( $run->options['user_ids'] ?? array() ) ) );
				$pos = max( 0, (int) ( $cursor['pos'] ?? 0 ) );
				if ( $pos >= count( $ids ) ) {
					return null;
				}
				$batch   = array_slice( $ids, $pos, self::BATCH );
				$results = Services::offerings()->enrol_many( (int) ( $run->options['offering'] ?? 0 ), $batch, $run->actor(), $run->id, ! empty( $run->options['move'] ) );
				$totals  = array( 'learners' => count( $batch ) );
				foreach ( $results as $result ) {
					if ( 'refused' === $result['outcome'] ) {
						$totals['refused'][ $result['reason'] ] = ( $totals['refused'][ $result['reason'] ] ?? 0 ) + 1;
					} else {
						$totals['counts'][ $result['outcome'] ] = ( $totals['counts'][ $result['outcome'] ] ?? 0 ) + 1;
					}
				}
				Services::runs()->add_totals( $run->id, $totals );
				return array( 'pos' => $pos + count( $batch ) );
			}
		);
	}
}

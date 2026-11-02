<?php

namespace RoosterLMS\Ledger;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Import\Lms\RunEvents;

defined( 'ABSPATH' ) || exit;

final class EventWriter {

	public function record( Event ...$events ): void {
		if ( array() === $events ) {
			return;
		}
		global $wpdb;
		$now    = Transaction::now();
		$values = array();
		$runs   = array();
		foreach ( $events as $e ) {
			$runs[]   = $e->actor->is_import() ? $e->actor->ref_id : 0;
			$value    = null === $e->value ? SqlPart::of( 'NULL' ) : SqlPart::of( '%f', $e->value );
			$values[] = SqlPart::of(
				'(%s, %s, %d, %d, %d, %d, %d, %d, %d, %d, ',
				$e->occurred_at ?? $now,
				$now,
				$e->verb->value,
				$e->user_id,
				$e->course_id,
				$e->item_id,
				$e->org_id,
				$e->cycle,
				$e->actor->user_id,
				$e->actor->source->value
			)->add( $value )->add( SqlPart::of( ', %d)', $e->ref_id ) );
		}
		$insert = SqlPart::of( 'INSERT INTO %i (occurred_at, recorded_at, verb, user_id, course_id, item_id, org_id, cycle, actor_id, source, value, ref_id) VALUES ', Db::table( 'events' ) );
		if ( max( $runs ) > 0 ) {
			RunEvents::insert_linked( $insert, $values, $runs );
			return;
		}
		Db::query( $insert->add( SqlPart::join( ', ', $values ) ) );
	}
}

<?php

namespace RoosterLMS\Assessment;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Authorize;
use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class Quarantine {

	public static function suspend( array $question_ids, Actor $actor ): int {
		return self::move( $question_ids, QuestionState::ACTIVE, QuestionState::SUSPENDED, $actor );
	}

	public static function release( array $question_ids, Actor $actor ): int {
		return self::move( $question_ids, QuestionState::SUSPENDED, QuestionState::ACTIVE, $actor );
	}

	private static function move( array $question_ids, QuestionState $from, QuestionState $to, Actor $actor ): int {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $question_ids ), static fn( int $id ): bool => $id > 0 ) ) );
		if ( array() === $ids ) {
			return 0;
		}
		return (int) Transaction::run(
			static function () use ( $ids, $from, $to, $actor ): int {
				$in    = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
				$rows  = Db::rows( 'SELECT q.id, q.unit_id, q.state, u.home_post_id FROM %i q JOIN %i u ON u.id = q.unit_id WHERE q.id IN (' . $in . ') FOR UPDATE', array_merge( array( Db::table( 'questions' ), Db::table( 'units' ) ), $ids ) );
				$units = array();
				$found = array();
				foreach ( $rows as $row ) {
					$units[ (int) $row['unit_id'] ] = (int) $row['home_post_id'];
					if ( $from->value === (int) $row['state'] ) {
						$found[] = (int) $row['id'];
					}
				}
				foreach ( $units as $post_id ) {
					Authorize::edit_post( $actor, $post_id );
				}
				if ( array() === $found ) {
					return 0;
				}
				$changed = Db::query( 'UPDATE %i SET state = %d WHERE id IN (' . implode( ',', array_fill( 0, count( $found ), '%d' ) ) . ') AND state = %d', array_merge( array( Db::table( 'questions' ), $to->value ), $found, array( $from->value ) ) );
				Transaction::after_commit(
					static function () use ( $units ): void {
						foreach ( array_keys( $units ) as $unit_id ) {
							Services::quiz_repo()->forget( $unit_id );
						}
					}
				);
				return $changed;
			}
		);
	}
}

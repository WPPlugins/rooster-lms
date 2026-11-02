<?php

namespace RoosterLMS\Assessment\Reports;

use RoosterLMS\Assessment\Attempt;
use RoosterLMS\Assessment\AttemptStatus;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class AttemptAllowances {

	public function grant( int $attempt_id, Actor $staff ): bool {
		$attempt = Services::attempt_repo()->get( $attempt_id );
		if ( null === $attempt ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		if ( ! $staff->is_trusted() && ( $staff->is_learner() || ! AnswerCorrections::may_correct( $staff->user_id, $attempt ) ) ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		return (bool) Transaction::run(
			static function () use ( $attempt, $staff ): bool {
			Services::people()->lock( $attempt->user_id );
				$counted = self::submitted( $attempt->user_id, $attempt->item_id, $attempt->cycle );
				if ( self::read( $attempt->user_id, $attempt->item_id, $attempt->cycle, $counted, true ) ) {
					return false;
				}
				Db::query( 'INSERT INTO %i (user_id, item_id, cycle, extra, base, granted_by, granted_at) VALUES (%d, %d, %d, 1, %d, %d, %s) ON DUPLICATE KEY UPDATE extra = 1, base = VALUES(base), granted_by = VALUES(granted_by), granted_at = VALUES(granted_at)', Db::table( 'attempt_allowances' ), $attempt->user_id, $attempt->item_id, $attempt->cycle, $counted, $staff->user_id, Transaction::now() );
				return true;
			}
		);
	}

	public static function read( int $user_id, int $item_id, int $cycle, int $counted, bool $lock = false ): bool {
		global $wpdb;
		$row = Db::row( SqlPart::of( 'SELECT base, extra FROM %i WHERE user_id = %d AND item_id = %d AND cycle = %d', Db::table( 'attempt_allowances' ), $user_id, $item_id, $cycle )->add( ( $lock ? ' FOR UPDATE' : ' /* outside-tx */' ) ) );
		return null !== $row && $counted < (int) $row['base'] + (int) $row['extra'];
	}

	public static function submitted( int $user_id, int $item_id, int $cycle ): int {
		return (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE user_id = %d AND item_id = %d AND cycle = %d AND status <> %d', Db::table( 'attempts' ), $user_id, $item_id, $cycle, AttemptStatus::OPEN->value );
	}

	public static function may_grant( Attempt $a, int $user_id ): bool {
		return AttemptStatus::OPEN !== $a->status && AnswerCorrections::may_correct( $user_id, $a );
	}
}

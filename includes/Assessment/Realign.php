<?php

namespace RoosterLMS\Assessment;

use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\Jobs\RunStatus;

defined( 'ABSPATH' ) || exit;

final class Realign {

	public const OPTION = 'rooster_lms_realign_last';

	private const KEEP = 200;

	private static int $deferred = 0;

	public static function deferred( callable $callback ) {
		++self::$deferred;
		try {
			return $callback();
		} finally {
			--self::$deferred;
		}
	}

	public static function on_versioned( $versions, $unit_id ): void {
		unset( $unit_id );
		if ( self::$deferred > 0 || ! is_array( $versions ) ) {
			return;
		}
		if ( ! apply_filters( 'rooster_lms_realign_on_save', true ) ) {
			return;
		}
		$ids = array();
		foreach ( $versions as $v ) {
			$changes = (int) ( $v['changes'] ?? 0 );
			if ( 0 !== ( $changes & ~VersionChange::FORCED->value ) ) {
				$ids[] = (int) ( $v['question_id'] ?? 0 );
			}
		}
		if ( array() !== $ids ) {
			$user = get_current_user_id();
			self::questions( $ids, $user > 0 ? Actor::staff( $user ) : Actor::system() );
		}
	}

	public static function questions( array $questions, Actor $actor ): array {
		$out       = self::zero();
		$questions = array_values( array_unique( array_filter( array_map( 'intval', $questions ) ) ) );
		if ( array() === $questions ) {
			return $out;
		}
		$by = array();
		foreach ( Db::rows( 'SELECT DISTINCT a.unit_id, aa.question_id FROM %i aa JOIN %i a ON a.id = aa.attempt_id WHERE (aa.flags & %d) = 0 AND aa.question_id IN (' . implode( ',', array_fill( 0, count( $questions ), '%d' ) ) . ')', array_merge( array( Db::table( 'attempt_answers' ), Db::table( 'attempts' ), AttemptRepository::KEEPS_GRADE ), $questions ) ) as $row ) {
			$by[ (int) $row['unit_id'] ][] = (int) $row['question_id'];
		}
		$regrades = Services::regrades();
		foreach ( $by as $unit => $ids ) {
			$one = self::zero();
			try {
				$preview = $regrades->preview( $unit, $ids, $actor, array(), RegradeService::REGRADE );
				if ( RunStatus::DONE !== $preview->status ) {
					$one['queued'] = 1;
				} else {
					$one['aligned']        = (int) ( $preview->totals['scanned'] ?? 0 );
					$one['recalculated']   = (int) ( $preview->totals['changed'] ?? 0 );
					$one['now_pass']       = (int) ( $preview->totals['fail_to_pass'] ?? 0 );
					$one['no_longer_pass'] = (int) ( $preview->totals['pass_to_fail'] ?? 0 );
					$run                   = $regrades->apply( $preview->id, false, $actor );
					if ( $one['aligned'] <= RegradeService::INLINE ) {
						Services::runs()->run_until_done( $run->id );
					}
				}
			} catch ( DomainError $e ) {
				unset( $e );
				$one['failed'] = 1;
			}
			self::remember( $unit, $one );
			foreach ( $one as $key => $value ) {
				$out[ $key ] += $value;
			}
		}
		return $out;
	}

	public static function last( int $unit ): ?array {
		$all = get_option( self::OPTION );
		return is_array( $all ) && is_array( $all[ $unit ] ?? null ) ? array_map( 'intval', $all[ $unit ] ) : null;
	}

	private static function remember( int $unit, array $one ): void {
		$all = get_option( self::OPTION );
		$all = is_array( $all ) ? $all : array();
		unset( $all[ $unit ] );
		$all[ $unit ] = array( 'time' => time() ) + $one;
		if ( count( $all ) > self::KEEP ) {
			$all = array_slice( $all, -self::KEEP, null, true );
		}
		update_option( self::OPTION, $all, false );
	}

	private static function zero(): array {
		return array(
			'aligned'        => 0,
			'recalculated'   => 0,
			'now_pass'       => 0,
			'no_longer_pass' => 0,
			'queued'         => 0,
			'failed'         => 0,
		);
	}
}

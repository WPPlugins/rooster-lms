<?php

namespace RoosterLMS\Import\Lms;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Jobs\Run;
use RoosterLMS\Ledger\EventSource;
use RoosterLMS\Ledger\Verb;

defined( 'ABSPATH' ) || exit;

final class RunEvents {

	public const VERBS = array( Verb::GRANTED, Verb::REVOKED, Verb::GRANT_SOURCE_ADDED, Verb::ENROLLED, Verb::ITEM_DONE, Verb::STARTED, Verb::COMPLETED, Verb::MEMBER_ADDED, Verb::ORG_CREATED );

	public const FROM_OPTION = 'rooster_lms_run_events_from';

	private const CHUNK = 1000;

	private static ?int $step = null;

	public static function mark_start(): void {
		if ( false !== get_option( self::FROM_OPTION, false ) ) {
			return;
		}
		$max = (int) Db::value( 'SELECT COALESCE(MAX(id), 0) FROM %i', Db::table( 'runs' ) );
		add_option( self::FROM_OPTION, $max + 1, '', false );
	}

	public static function linked( int $run_id ): bool {
		return $run_id >= (int) get_option( self::FROM_OPTION, 0 );
	}

	public static function insert_linked( SqlPart $insert, array $tuples, array $runs ): void {
		$tuples = array_values( $tuples );
		$runs   = array_values( $runs );
		$ids    = array();
		$step   = self::step();
		if ( $step > 0 ) {
			Db::query( $insert->add( SqlPart::join( ', ', $tuples ) ) );
			$first = Db::insert_id();
			foreach ( array_keys( $tuples ) as $i ) {
				$ids[ $i ] = $first + $i * $step;
			}
		} else {
			foreach ( $tuples as $i => $tuple ) {
				Db::query( $insert->add( $tuple ) );
				$ids[ $i ] = Db::insert_id();
			}
		}
		$pairs = array();
		foreach ( $runs as $i => $run ) {
			if ( $run > 0 && ( $ids[ $i ] ?? 0 ) > 0 ) {
				$pairs[] = array( (int) $run, (int) $ids[ $i ] );
			}
		}
		self::link( $pairs );
	}

	public static function link( array $pairs ): void {
		global $wpdb;
		foreach ( array_chunk( $pairs, self::CHUNK ) as $chunk ) {
			$values = array();
			foreach ( $chunk as $pair ) {
				$values[] = SqlPart::of( '(%d, %d)', $pair[0], $pair[1] );
			}
			Db::query( SqlPart::of( 'INSERT IGNORE INTO %i (run_id, event_id) VALUES ', Db::table( 'import_run_events' ) )->add( SqlPart::join( ', ', $values ) ) );
		}
	}

	private static function step(): int {
		if ( null === self::$step ) {
			try {
				$row        = Db::row( 'SELECT @@innodb_autoinc_lock_mode AS mode, @@auto_increment_increment AS step' );
				self::$step = null !== $row && in_array( (int) $row['mode'], array( 0, 1 ), true ) ? max( 1, (int) $row['step'] ) : 0;
			} catch ( \Throwable $e ) {
				unset( $e );
				self::$step = 0;
			}
		}
		return self::$step;
	}

	public static function reset( ?int $step = null ): void {
		self::$step = $step;
	}

	public static function delete( Run $run, float $deadline ): bool {
		global $wpdb;
		if ( self::linked( $run->id ) ) {
			do {
				$ids = array_map( 'intval', Db::col( 'SELECT event_id FROM %i WHERE run_id = %d ORDER BY event_id LIMIT %d', Db::table( 'import_run_events' ), $run->id, self::CHUNK ) );
				if ( array() === $ids ) {
					return false;
				}
				Db::query( SqlPart::of( 'DELETE FROM %i WHERE source = %d', Db::table( 'events' ), EventSource::IMPORT->value )->add( SqlPart::and_in( 'id', $ids ) ) );
				Db::query( SqlPart::of( 'DELETE FROM %i WHERE run_id = %d', Db::table( 'import_run_events' ), $run->id )->add( SqlPart::and_in( 'event_id', $ids ) ) );
			} while ( microtime( true ) < $deadline );
			return true;
		}
		$verbs = array_map( static fn( Verb $v ): int => $v->value, self::VERBS );
		$sql   = SqlPart::of( 'DELETE FROM %i WHERE source = %d AND ref_id = %d AND verb IN (' . implode( ',', array_fill( 0, count( $verbs ), '%d' ) ) . ')', array_merge( array( Db::table( 'events' ), EventSource::IMPORT->value, $run->id ), $verbs ) );
		$sql = $sql->add( null === $run->started_at ? SqlPart::of( '' ) : SqlPart::of( ' AND recorded_at >= %s', $run->started_at ) );
		do {
			$deleted = Db::query( $sql->add( ' ORDER BY id LIMIT 1000' ) );
		} while ( $deleted > 0 && microtime( true ) < $deadline );
		return $deleted > 0;
	}
}

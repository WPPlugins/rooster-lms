<?php

namespace RoosterLMS\Import;

use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Users;
use RoosterLMS\Jobs\Run;
use RoosterLMS\Jobs\RunControl;
use RoosterLMS\Jobs\RunStatus;
use RoosterLMS\Ledger\EventSource;

defined( 'ABSPATH' ) || exit;

final class ImportService {

	private const ACTIVITY_SOURCES = array( EventSource::LEARNER, EventSource::ADMIN, EventSource::MANAGER, EventSource::API, EventSource::BRIDGE );

	private ?array $sources = null;

	public function sources(): array {
		if ( null !== $this->sources ) {
			return $this->sources;
		}
		$list          = apply_filters( 'rooster_lms_import_sources', array() );
		$this->sources = array();
		foreach ( is_array( $list ) ? $list : array() as $source ) {
			if ( $source instanceof Source && '' !== $source->id() && strlen( $source->id() ) <= 20 ) {
				$this->sources[ $source->id() ] = $source;
			}
		}
		return $this->sources;
	}

	public function source( string $id ): Source {
		$source = $this->sources()[ $id ] ?? null;
		if ( null === $source ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		return $source;
	}

	public function detect_all(): array {
		$out = array();
		foreach ( $this->sources() as $id => $source ) {
			$out[ $id ] = $source->detect();
		}
		return $out;
	}

	public function preview( string $source, array $options, Actor $actor ): ImportPreview {
		self::authorize( $actor );
		$src   = $this->source( $source );
		$ctx   = $this->context( $this->draft( $src->id(), $options, $actor ), $src->id(), true );
		$steps = array();
		foreach ( $src->steps() as $step ) {
			$steps[ $step->key() ] = $step->count( $ctx );
		}
		return new ImportPreview( $steps, $src->preflight( $ctx ), $src->detect()->components );
	}

	public function start( string $source, array $options, Actor $actor ): Run {
		self::authorize( $actor );
		$src = $this->source( $source );
		$this->assert_idle( $src->id() );
		$blocking = $src->preflight( $this->context( $this->draft( $src->id(), $options, $actor ), $src->id(), true ) );
		if ( array() !== $blocking ) {
			DomainError::raise(
				ErrorCode::INVALID,
				array(
					'reason' => 'preflight',
					'checks' => array_values( array_unique( array_map( static fn( array $b ): string => (string) $b['check'], $blocking ) ) ),
				)
			);
		}
		$options['source'] = $src->id();
		return \RoosterLMS\Domain\Services::runs()->create( 'import:' . $src->id(), $options, $actor );
	}

	public function undo( int $run_id, Actor $actor, bool $force = false ): Run {
		self::authorize( $actor );
		$runs = \RoosterLMS\Domain\Services::runs();
		$run  = $runs->get( $run_id );
		if ( null === $run || 'import' !== $run->handler_kind() ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$source = $run->subject();
		$this->assert_idle( $source );
		$newest = (int) Db::value( 'SELECT id FROM %i WHERE kind = %s AND status <> %d ORDER BY id DESC LIMIT 1', \RoosterLMS\Data\Db::table( 'runs' ), 'import:' . $source, RunStatus::UNDONE->value );
		if ( $newest !== $run_id || RunStatus::UNDONE === $run->status ) {
			DomainError::raise( ErrorCode::RUN_STATE, array( 'reason' => 'not_newest' ) );
		}
		if ( ! $force && $this->has_activity( $run ) ) {
			DomainError::raise( ErrorCode::RUN_STATE, array( 'reason' => 'activity' ) );
		}
		return $runs->create(
			'import_undo:' . $source,
			array(
				'source'     => $source,
				'target_run' => $run_id,
				'force'      => $force,
			),
			$actor,
			$run_id
		);
	}

	public function completed( string $source ): ?Run {
		$row = Db::row( 'SELECT * FROM %i WHERE kind = %s AND status = %d ORDER BY id DESC LIMIT 1', Db::table( 'runs' ), 'import:' . $source, RunStatus::DONE->value );
		return null === $row ? null : Run::from_row( $row );
	}

	public function finished( string $source ): ?Run {
		foreach ( Db::rows( 'SELECT * FROM %i WHERE kind = %s AND status IN (%d, %d) ORDER BY id DESC LIMIT 20', Db::table( 'runs' ), 'import:' . $source, RunStatus::DONE->value, RunStatus::FAILED->value ) as $row ) {
			$run = Run::from_row( $row );
			if ( RunStatus::DONE === $run->status || $run->ended_with_errors() ) {
				return $run;
			}
		}
		return null;
	}

	public function active( string $source ): ?Run {
		$row = Db::row(

				'SELECT * FROM %i WHERE kind IN (%s, %s) AND status IN (%d, %d, %d) ORDER BY id DESC LIMIT 1',
				Db::table( 'runs' ),
				'import:' . $source,
				'import_undo:' . $source,
				RunStatus::QUEUED->value,
				RunStatus::RUNNING->value,
				RunStatus::PAUSED->value

		);
		return null === $row ? null : Run::from_row( $row );
	}

	public function undoable( string $source ): ?Run {
		$row = Db::row( 'SELECT * FROM %i WHERE kind = %s AND status <> %d ORDER BY id DESC LIMIT 1', Db::table( 'runs' ), 'import:' . $source, RunStatus::UNDONE->value );
		$run = null === $row ? null : Run::from_row( $row );
		return null !== $run && $run->status->is_final() ? $run : null;
	}

	public function states( array $sources ): array {
		$out = array();
		foreach ( $sources as $source ) {
			$out[ (string) $source ] = array(
				'active'    => null,
				'completed' => null,
				'undoable'  => null,
			);
		}
		if ( array() === $out ) {
			return $out;
		}
		$imports = array_map( static fn( string $s ): string => 'import:' . $s, array_keys( $out ) );
		$undos   = array_map( static fn( string $s ): string => 'import_undo:' . $s, array_keys( $out ) );
		$all     = array_merge( $imports, $undos );
		$table   = Db::table( 'runs' );
		$live    = array( RunStatus::QUEUED->value, RunStatus::RUNNING->value, RunStatus::PAUSED->value );
		$rows   = Db::rows(

				'SELECT * FROM %i WHERE id IN (SELECT MAX(id) FROM %i WHERE kind IN (' . implode( ',', array_fill( 0, count( $all ), '%s' ) ) . ') AND status IN (%d, %d, %d) GROUP BY kind'
				. ' UNION ALL SELECT MAX(id) FROM %i WHERE kind IN (' . implode( ',', array_fill( 0, count( $imports ), '%s' ) ) . ') AND status = %d GROUP BY kind'
				. ' UNION ALL SELECT MAX(id) FROM %i WHERE kind IN (' . implode( ',', array_fill( 0, count( $imports ), '%s' ) ) . ') AND status <> %d GROUP BY kind) ORDER BY id DESC',
				array_merge( array( $table, $table ), $all, $live, array( $table ), $imports, array( RunStatus::DONE->value, $table ), $imports, array( RunStatus::UNDONE->value ) )

		);
		$newest = array();
		foreach ( $rows as $row ) {
			$run    = Run::from_row( $row );
			$source = $run->subject();
			if ( ! isset( $out[ $source ] ) ) {
				continue;
			}
			if ( null === $out[ $source ]['active'] && in_array( $run->status->value, $live, true ) ) {
				$out[ $source ]['active'] = $run;
			}
			if ( 'import' !== $run->handler_kind() ) {
				continue;
			}
			if ( null === $out[ $source ]['completed'] && RunStatus::DONE === $run->status ) {
				$out[ $source ]['completed'] = $run;
			}
			if ( ! isset( $newest[ $source ] ) && RunStatus::UNDONE !== $run->status ) {
				$newest[ $source ]          = true;
				$out[ $source ]['undoable'] = $run->status->is_final() ? $run : null;
			}
		}
		return $out;
	}

	public function report( int $run_id, int $after_id = 0, int $limit = 100 ): array {
		return ( new Findings() )->page( $run_id, $after_id, $limit );
	}

	public function context( Run $run, string $source, bool $dry_run ): ImportContext {
		return new ImportContext( $run, Actor::import( $run->id ), $run->options, new Ledger( $source ), new Findings(), $dry_run );
	}

	private function has_activity( Run $run ): bool {
		$since   = (string) ( $run->started_at ?? '1970-01-01 00:00:00' );
		$sources = array_map( static fn( EventSource $s ): int => $s->value, self::ACTIVITY_SOURCES );
		$orgs    = Db::value(

				'SELECT e.id FROM %i im JOIN %i e ON e.org_id = im.object_id
				WHERE im.run_id = %d AND im.object_type = %d AND e.recorded_at >= %s AND e.source IN (' . implode( ',', array_fill( 0, count( $sources ), '%d' ) ) . ') LIMIT 1',
				array_merge( array( Db::table( 'import_map' ), Db::table( 'events' ), $run->id, ImportObject::ORG->value, $since ), $sources )

		);
		$courses = null !== $orgs ? null : Db::value(

				'SELECT e.id FROM %i im JOIN %i e ON e.course_id = im.object_id
				WHERE im.run_id = %d AND im.object_type = %d AND e.recorded_at >= %s AND e.source IN (' . implode( ',', array_fill( 0, count( $sources ), '%d' ) ) . ') LIMIT 1',
				array_merge( array( Db::table( 'import_map' ), Db::table( 'events' ), $run->id, ImportObject::COURSE->value, $since ), $sources )

		);
		return null !== $orgs || null !== $courses;
	}

	private function assert_idle( string $source ): void {
		$busy = Db::value(

				'SELECT id FROM %i WHERE kind IN (%s, %s) AND status IN (%d, %d, %d) LIMIT 1',
				Db::table( 'runs' ),
				'import:' . $source,
				'import_undo:' . $source,
				RunStatus::QUEUED->value,
				RunStatus::RUNNING->value,
				RunStatus::PAUSED->value

		);
		if ( null !== $busy ) {
			DomainError::raise( ErrorCode::RUN_STATE, array( 'reason' => 'busy' ) );
		}
	}

	private function draft( string $source, array $options, Actor $actor ): Run {
		$options['source'] = $source;
		return new Run( 0, 'import:' . $source, RunStatus::QUEUED, true, array(), array(), $options, $actor->user_id, 0, RunControl::NONE, null, null, null, null );
	}

	private static function authorize( Actor $actor ): void {
		if ( $actor->is_trusted() ) {
			return;
		}
		if ( $actor->user_id <= 0 || ! Users::can( $actor->user_id, 'rooster_lms_import' ) ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
	}
}

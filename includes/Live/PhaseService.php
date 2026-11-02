<?php

namespace RoosterLMS\Live;

use RoosterLMS\Core\Clock;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Ledger\Event;
use RoosterLMS\Ledger\EventWriter;
use RoosterLMS\Ledger\Verb;

defined( 'ABSPATH' ) || exit;

final class PhaseService {

	public const START_BEFORE_MIN = 15;

	public const OVERRUN_MIN = 120;

	public static function now(): \DateTimeImmutable {
		return new \DateTimeImmutable( '@' . Clock::timestamp() );
	}

	public function phase( Occurrence $o, Session $s, ?\DateTimeImmutable $now = null ): Phase {
		$now = $now ?? self::now();
		if ( Phase::RECORDED === $o->phase || Phase::ENDED === $o->phase ) {
			return $o->phase;
		}
		if ( Phase::LIVE === $o->phase ) {
			return $now >= $o->end()->modify( '+' . self::OVERRUN_MIN . ' minutes' ) ? Phase::ENDED : Phase::LIVE;
		}
		if ( $now >= $o->end() ) {
			return Phase::ENDED;
		}
		if ( $now >= $o->start()->modify( '-' . max( 0, $s->join_before_min ) . ' minutes' ) ) {
			return Phase::LIVE;
		}
		return Phase::SCHEDULED;
	}

	public function unit_phase( int $unit_id, ?\DateTimeImmutable $now = null ): Phase {
		$now      = $now ?? self::now();
		$sessions = array();
		foreach ( Services::live_session_repo()->for_unit( $unit_id ) as $session ) {
			if ( $session->is_active() ) {
				$sessions[ $session->id ] = $session;
			}
		}
		if ( array() === $sessions ) {
			return Phase::ENDED;
		}
		$before = 0;
		foreach ( $sessions as $session ) {
			$before = max( $before, $session->join_before_min, self::START_BEFORE_MIN );
		}
		$horizon = $now->modify( '+' . $before . ' minutes' )->format( 'Y-m-d H:i:s' );
		$rows    = Db::rows( 'SELECT * FROM %i WHERE session_id IN (' . implode( ',', array_fill( 0, count( $sessions ), '%d' ) ) . ') AND state = %d AND starts_at <= %s ORDER BY starts_at DESC LIMIT 20', array_merge( array( Db::table( 'live_occurrences' ) ), array_keys( $sessions ), array( Occurrence::SCHEDULED, $horizon ) ) );
		$latest  = null;
		foreach ( $rows as $row ) {
			$o     = Occurrence::from_row( $row );
			$phase = $this->phase( $o, $sessions[ $o->session_id ], $now );
			if ( Phase::LIVE === $phase ) {
				return Phase::LIVE;
			}
			if ( null === $latest && Phase::SCHEDULED !== $phase ) {
				$latest = $phase;
			}
		}
		return $latest ?? Phase::SCHEDULED;
	}

	public function start( int $occurrence_id, Actor $actor ): Occurrence {
		return $this->transition(
			$occurrence_id,
			$actor,
			function ( Occurrence $o, Session $s, \DateTimeImmutable $now ): ?array {
				$phase = $this->phase( $o, $s, $now );
				if ( Phase::LIVE === $o->phase && Phase::LIVE === $phase ) {
					return null;
				}
				if ( Phase::ENDED === $phase || Phase::RECORDED === $phase ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'phase' ) );
				}
				$window = max( self::START_BEFORE_MIN, $s->join_before_min );
				if ( $now < $o->start()->modify( '-' . $window . ' minutes' ) ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'too_early' ) );
				}
				return array( 'phase' => Phase::LIVE );
			}
		);
	}

	public function end( int $occurrence_id, Actor $actor ): Occurrence {
		return $this->transition(
			$occurrence_id,
			$actor,
			function ( Occurrence $o, Session $s, \DateTimeImmutable $now ): ?array {
				$phase = $this->phase( $o, $s, $now );
				if ( Phase::RECORDED === $o->phase || Phase::ENDED === $o->phase ) {
					return null;
				}
				if ( Phase::SCHEDULED === $phase ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'phase' ) );
				}
				return array( 'phase' => Phase::ENDED );
			}
		);
	}

	public function attach_recording( int $occurrence_id, RecordingKind $kind, int|string $value, Actor $actor ): Occurrence {
		$columns = self::recording_columns( $kind, $value );
		return $this->transition(
			$occurrence_id,
			$actor,
			static function ( Occurrence $o, Session $s, \DateTimeImmutable $now ) use ( $columns ): ?array {
				unset( $s );
				if ( $now < $o->start() && Phase::SCHEDULED === $o->phase ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'phase' ) );
				}
				return array( 'phase' => Phase::RECORDED ) + $columns;
			},
			true
		);
	}

	public function detach_recording( int $occurrence_id, Actor $actor ): Occurrence {
		return $this->transition(
			$occurrence_id,
			$actor,
			static function ( Occurrence $o ): ?array {
				if ( RecordingKind::NONE === $o->recording_kind && Phase::RECORDED !== $o->phase ) {
					return null;
				}
				return array( 'phase' => Phase::ENDED ) + self::recording_columns( RecordingKind::NONE, '' );
			}
		);
	}

	public function set_note( int $occurrence_id, string $note, Actor $actor ): Occurrence {
		$note = mb_substr( sanitize_textarea_field( $note ), 0, 2000 );
		$this->authorize( $occurrence_id, $actor );
		Transaction::run(
			static function () use ( $occurrence_id, $note ): void {
			Db::row( 'SELECT id FROM %i WHERE id = %d FOR UPDATE', Db::table( 'live_occurrences' ), $occurrence_id );
				Db::query( 'UPDATE %i SET note = %s WHERE id = %d', Db::table( 'live_occurrences' ), $note, $occurrence_id );
			}
		);
		return $this->load( $occurrence_id )[0];
	}

	public function recording_for( int $occurrence_id, int $user_id ): ?array {
		$loaded = $this->load( $occurrence_id, false );
		if ( null === $loaded ) {
			return null;
		}
		list( $o, $s ) = $loaded;
		if ( RecordingKind::NONE === $o->recording_kind ) {
			return null;
		}
		$editor = Services::live_visibility()->can_edit( $s, $user_id );
		if ( ! $editor && ( Phase::RECORDED !== $o->phase || ! Services::live_visibility()->can_join( $s, $user_id ) ) ) {
			return null;
		}
		return array(
			'kind'    => $o->recording_kind,
			'unit_id' => $o->recording_unit_id,
			'url'     => RecordingKind::LINK === $o->recording_kind ? Crypto::open( $o->recording_url_sealed ) : '',
			'file'    => RecordingKind::FILE === $o->recording_kind ? RecordingStore::resolve( $o->recording_file ) : '',
			'mime'    => $o->recording_mime,
			'size'    => $o->recording_size,
		);
	}

	private function transition( int $occurrence_id, Actor $actor, callable $decide, bool $recording = false ): Occurrence {
		$this->authorize( $occurrence_id, $actor );
		Transaction::run(
			static function () use ( $occurrence_id, $actor, $decide, $recording ): bool {
				global $wpdb;
				$row = Db::row( 'SELECT * FROM %i WHERE id = %d FOR UPDATE', Db::table( 'live_occurrences' ), $occurrence_id );
				if ( null === $row ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				$o = Occurrence::from_row( $row );
				$s = Services::live_session_repo()->get( $o->session_id );
				if ( null === $s ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				if ( $o->is_cancelled() ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'cancelled' ) );
				}
				$columns = $decide( $o, $s, self::now() );
				if ( null === $columns ) {
					return false;
				}
				$phase = $columns['phase'];
				unset( $columns['phase'] );
				$set = SqlPart::of( 'phase = %d, phase_at = %s, phase_by = %d', $phase->value, Transaction::now(), $actor->user_id );
				foreach ( $columns as $column => $value ) {
					$set = $set->add( null === $value ? SqlPart::of( ', %i = NULL', $column ) : ( is_int( $value ) ? SqlPart::of( ', %i = %d', $column, $value ) : SqlPart::of( ', %i = %s', $column, $value ) ) );
				}
				Db::query( SqlPart::of( 'UPDATE %i SET ', Db::table( 'live_occurrences' ) )->add( $set )->add( SqlPart::of( ' WHERE id = %d', $occurrence_id ) ) );
				( new EventWriter() )->record( new Event( Verb::LIVE_PHASE_CHANGED, $actor, 0, $s->course_id, 0, 0, 0, (float) $phase->value, $occurrence_id ) );
				$session_id = $s->id;
				Transaction::after_commit(
					static function () use ( $occurrence_id, $session_id, $phase, $actor, $recording, $columns ): void {
						do_action( 'rooster_lms_live_phase_changed', $occurrence_id, $session_id, $phase->slug(), $actor->user_id );
						if ( $recording ) {
							do_action( 'rooster_lms_recording_attached', $occurrence_id, $session_id, ( RecordingKind::tryFrom( (int) ( $columns['recording_kind'] ?? 0 ) ) ?? RecordingKind::NONE )->slug() );
						}
					}
				);
				return true;
			}
		);
		return $this->load( $occurrence_id )[0];
	}

	private static function recording_columns( RecordingKind $kind, int|string $value ): array {
		$columns = array(
			'recording_kind'    => $kind->value,
			'recording_unit_id' => null,
			'recording_url'     => null,
			'recording_file'    => '',
			'recording_mime'    => '',
			'recording_size'    => 0,
			'recording_at'      => RecordingKind::NONE === $kind ? null : Transaction::now(),
		);
		if ( RecordingKind::UNIT === $kind ) {
			$unit = (int) $value;
			if ( $unit <= 0 || array() === Services::unit_repo()->get_many( array( $unit ) ) ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'recording' ) );
			}
			$columns['recording_unit_id'] = $unit;
		} elseif ( RecordingKind::LINK === $kind ) {
			$url = esc_url_raw( trim( (string) $value ), array( 'http', 'https' ) );
			if ( '' === $url ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'recording' ) );
			}
			$columns['recording_url'] = Crypto::seal( $url );
		} elseif ( RecordingKind::FILE === $kind ) {
			$relative = ltrim( str_replace( '\\', '/', trim( (string) $value ) ), '/' );
			$path     = RecordingStore::resolve( $relative );
			if ( '' === $path ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'recording' ) );
			}
			$columns['recording_file'] = $relative;
			$columns['recording_mime'] = (string) RecordingStore::mime( $relative );
			$columns['recording_size'] = (int) filesize( $path );
		}
		return $columns;
	}

	private function authorize( int $occurrence_id, Actor $actor ): void {
		$loaded = $this->load( $occurrence_id, false );
		if ( null === $loaded ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		if ( $actor->is_trusted() ) {
			return;
		}
		if ( $actor->is_learner() || ! Services::live_visibility()->can_edit( $loaded[1], $actor->user_id ) ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
	}

	private function load( int $occurrence_id, bool $required = true ): ?array {
		$row = Db::row( 'SELECT * FROM %i WHERE id = %d', Db::table( 'live_occurrences' ), $occurrence_id );
		$o   = null === $row ? null : Occurrence::from_row( $row );
		$s   = null === $o ? null : Services::live_session_repo()->get( $o->session_id );
		if ( null === $o || null === $s ) {
			if ( $required ) {
				DomainError::raise( ErrorCode::NOT_FOUND );
			}
			return null;
		}
		return array( $o, $s );
	}
}

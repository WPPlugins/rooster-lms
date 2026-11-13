<?php

namespace RoosterLMS\Live;

use RoosterLMS\Certificates\CertificateRule;
use RoosterLMS\Certificates\CertTemplateKind;
use RoosterLMS\Content\CourseRepository;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Content\UnitType;
use RoosterLMS\Core\Clock;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Domain\Uses;
use RoosterLMS\I18n\Language;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\Providers;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Live\Providers\ERoomProvider;
use RoosterLMS\Live\Providers\OccurrenceSync;
use RoosterLMS\Live\Providers\Provider;
use RoosterLMS\Live\Providers\ProviderResult;
use RoosterLMS\Live\Providers\ZoomProvider;

defined( 'ABSPATH' ) || exit;

final class SessionService {

	public const TITLE_MAX = 190;

	public const PASSWORD_MAX = 64;

	public const DURATION_MAX = 1440;

	public const DURATION_DEFAULT = 60;

	public const ORGS_MAX = 500;

	public const ADOPT_KEYS = array( 'existing', 'eroom_post_id' );

	public const CANCELLED_STARTS = 'cancelled_starts';

	public const SYNC_FAILED = 'occurrence_sync_failed';

	public const SYNC_ERROR = 'sync_error';

	public const PROVIDER_REF_MAX = 255;

	private const FIRST_WITHIN_YEARS = 6;

	private int $occurrences_touched = 0;

	private bool $resyncing = false;

	private bool $restoring = false;

	public const TRASHED_FROM = 'trashed_from';

	private const OWN_OPTIONS = array( self::CANCELLED_STARTS, self::SYNC_FAILED, self::TRASHED_FROM );

	private static int $converting = 0;

	public function create( array $input, Actor $actor ): Session {
		$placement = Placement::from_slug( is_string( $input['placement'] ?? null ) ? $input['placement'] : Placement::STANDALONE->slug() );
		if ( null === $placement ) {
			self::invalid( 'placement' );
		}
		$target = $this->target( $placement, $input, $actor );
		$fields = $this->fields( $input, null );
		if ( null === $fields['titles'] || '' === ( $fields['title_default'] ?? '' ) ) {
			self::invalid( 'title', 'required' );
		}
		$provider = Services::live_providers()->get( $fields['provider']->slug() );
		$pi       = self::provider_input( $input, $actor );
		if ( null === $provider || ( ! $provider->available() && ! self::adopts( $pi, $actor, $fields['provider'] ) ) ) {
			self::invalid( 'provider', 'unavailable' );
		}
		$fields = self::finite( $fields );
		self::check_recurrence( $provider, $fields['rrule'] );
		$origin = self::origin( $input, $actor );

		$post_id = 0;
		$unit_id = $target['unit_id'];
		if ( Placement::LESSON === $placement && $unit_id <= 0 ) {
			list( $post_id, $unit_id ) = $this->create_live_unit( (string) $fields['title_default'], $target['course_id'], $actor );
		}
		try {
			$session = Transaction::run(
				function () use ( $placement, $target, $fields, $actor, $unit_id, $origin ): Session {
					global $wpdb;
					if ( $fields['venue_id'] > 0 && ! \RoosterLMS\Venues\VenueService::hold( $fields['venue_id'] ) ) {
						self::invalid( 'venue_id', 'not_found' );
					}
					$now = Transaction::now();
					if ( $origin > 0 ) {
						self::assert_origin_free( $origin, 0 );
					}
					$row = array(
						'unit_id'         => $unit_id > 0 ? $unit_id : null,
						'placement'       => $placement->value,
						'course_id'       => $target['course_id'] > 0 ? $target['course_id'] : null,
						'provider'        => $fields['provider']->value,
						'provider_ref'    => '',
						'eroom_post_id'   => $origin > 0 ? $origin : null,
						'timezone'        => $fields['timezone'],
						'starts_local'    => $fields['starts_local'],
						'starts_at'       => $fields['starts_at'],
						'duration_min'    => $fields['duration_min'],
						'rrule'           => $fields['rrule'],
						'ends_at'         => $fields['ends_at'],
						'join_url'        => null,
						'host_url'        => null,
						'password'        => $fields['password'],
						'join_before_min' => $fields['join_before_min'],
						'orgs_only'       => array() === ( $fields['org_ids'] ?? array() ) ? 0 : 1,
						'options'         => null === $fields['options'] || array() === $fields['options'] ? null : (string) wp_json_encode( $fields['options'] ),
						'state'           => SessionState::ACTIVE->value,
						'created_by'      => max( 0, $actor->user_id ),
						'created_at'      => $now,
						'updated_at'      => $now,
						'venue_id'        => $fields['venue_id'] > 0 ? $fields['venue_id'] : null,
						'delivery'        => $fields['delivery']->value,
						'capacity'        => $fields['capacity'],
						'stream_url'      => '' === $fields['stream_url'] ? null : Crypto::seal( $fields['stream_url'] ),
						'studio_url'      => '' === $fields['studio_url'] ? null : Crypto::seal( $fields['studio_url'] ),
						'certificate_tpl_id'  => $fields['certificate_tpl_id'],
						'certificate_rule'    => $fields['certificate_rule']->value,
						'certificate_min_pct' => $fields['certificate_min_pct'],
					);
					Db::query( SqlPart::of( 'INSERT INTO %i', Db::table( 'live_sessions' ) )->add( ' (' . implode( ', ', array_keys( $row ) ) . ') VALUES (' )->add( self::values( $row ) )->add( ')' ) );
					$id = Db::insert_id();
					if ( $id <= 0 ) {
						DomainError::raise( ErrorCode::DB );
					}
					Services::live_session_repo()->forget();
					$this->write_orgs( $id, $fields['org_ids'] ?? array() );
					if ( Placement::LESSON === $placement ) {
						$this->place_lesson( $id, $unit_id, $target['course_id'], $target['section_id'], $actor );
					} else {
						$this->write_titles( $id, $fields['titles'], $actor );
					}
					return $this->reload( $id );
				}
			);
		} catch ( \Throwable $e ) {
			if ( $post_id > 0 ) {
				wp_delete_post( $post_id, true );
			}
			throw $e;
		}
		try {
			$result = $provider->save( $session, $pi );
		} catch ( \Throwable $e ) {
			$this->discard( $session, $post_id );
			throw $e;
		}
		try {
			$session = Transaction::run(
				function () use ( $session, $result ): Session {
					Db::row( 'SELECT id FROM %i WHERE id = %d FOR UPDATE', Db::table( 'live_sessions' ), $session->id );
					$stored = $this->store_result( $session, $result );
					$this->materialise( $stored, self::clock(), $result->occurrences );
					return $stored;
				}
			);
		} catch ( \Throwable $e ) {
			self::undo_remote( $provider, self::with_result( $session, $result ) );
			$this->discard( $session, $post_id );
			throw $e;
		}
		$this->changed( $session->id, 'created' );
		return $session;
	}

	public function update( int $id, array $input, Actor $actor ): Session {
		$wants_active = 'active' === ( $input['state'] ?? null );
		$current      = $this->editable( $id, $actor, $wants_active && ( $actor->is_trusted() || $this->restoring ) );
		$reactivate   = SessionState::ACTIVE !== $current->state && $wants_active;
		if ( SessionState::CANCELLED === $current->state && ! $reactivate ) {
			self::invalid( 'state', 'cancelled' );
		}
		$placement = $current->placement;
		$section   = 0;
		$moved_in  = false;
		$target    = array(
			'course_id' => $current->course_id,
			'unit_id'   => $current->unit_id,
		);
		$moves     = array_key_exists( 'placement', $input ) || array_key_exists( 'unit_id', $input );
		if ( SessionState::TRASHED === $current->state && Placement::LESSON === $current->placement ) {
			$placement = Placement::STANDALONE;
			$target    = array(
				'course_id' => 0,
				'unit_id'   => 0,
			);
			$moves     = false;
		}
		if ( $moves ) {
			$wanted = Placement::from_slug( is_string( $input['placement'] ?? null ) ? $input['placement'] : $current->placement->slug() );
			if ( null === $wanted ) {
				self::invalid( 'placement' );
			}
			if ( ( Placement::APPOINTMENT === $current->placement ) !== ( Placement::APPOINTMENT === $wanted ) ) {
				self::invalid( 'placement', 'locked' );
			}
			if ( Placement::LESSON === $current->placement ) {
				if ( Placement::LESSON !== $wanted || ( array_key_exists( 'unit_id', $input ) && self::int( $input['unit_id'] ) !== $current->unit_id ) ) {
					self::invalid( 'placement', 'locked' );
				}
			} elseif ( Placement::LESSON === $wanted ) {
				if ( self::int( $input['unit_id'] ?? 0 ) <= 0 ) {
					self::invalid( 'placement', 'locked' );
				}
				$placement = $wanted;
				$found     = $this->target( $wanted, $input, $actor, $id );
				$section   = $found['section_id'];
				$moved_in  = true;
				$target    = array(
					'course_id' => $found['course_id'],
					'unit_id'   => $found['unit_id'],
				);
			} else {
				$placement = $wanted;
				$found     = $this->target( $wanted, $input + array( 'course_id' => $current->course_id ), $actor );
				$target    = array(
					'course_id' => $found['course_id'],
					'unit_id'   => $found['unit_id'],
				);
			}
		}
		$fields   = $this->fields( $input, $current );
		$switched = $fields['provider'] !== $current->provider;
		$provider = Services::live_providers()->get( $fields['provider']->slug() );
		$pi       = self::provider_input( $input, $actor );
		if ( null === $provider || ( $switched && ! $provider->available() && ! self::adopts( $pi, $actor, $fields['provider'] ) ) ) {
			self::invalid( 'provider', 'unavailable' );
		}
		$changed = self::meeting_changed( $current, $fields );
		$fields  = self::finite( $fields );
		self::check_recurrence( $provider, $fields['rrule'] );
		$converting = self::is_converting() && $actor->is_trusted();
		if ( self::eroom_owned( $current ) && ! \RoosterLMS\Live\ERoom\Linker::linking() && ! $converting && ( $switched || $changed ) ) {
			self::invalid( 'provider', 'eroom_owned' );
		}
		$old_provider = $switched && ! $converting ? Services::live_providers()->for_session( $current ) : null;
		$lesson_title = Placement::LESSON === $placement && null !== $fields['titles'] ? (string) $fields['title_current'] : '';

		$set = array(
			'unit_id'         => $target['unit_id'] > 0 ? $target['unit_id'] : null,
			'placement'       => $placement->value,
			'course_id'       => $target['course_id'] > 0 ? $target['course_id'] : null,
			'provider'        => $fields['provider']->value,
			'timezone'        => $fields['timezone'],
			'starts_local'    => $fields['starts_local'],
			'starts_at'       => $fields['starts_at'],
			'duration_min'    => $fields['duration_min'],
			'rrule'           => $fields['rrule'],
			'ends_at'         => $fields['ends_at'],
			'password'        => $fields['password'],
			'join_before_min' => $fields['join_before_min'],
			'updated_at'      => Transaction::now(),
			'venue_id'        => $fields['venue_id'] > 0 ? $fields['venue_id'] : null,
			'delivery'        => $fields['delivery']->value,
			'capacity'        => $fields['capacity'],
			'stream_url'      => '' === $fields['stream_url'] ? null : Crypto::seal( $fields['stream_url'] ),
			'studio_url'      => '' === $fields['studio_url'] ? null : Crypto::seal( $fields['studio_url'] ),
			'certificate_tpl_id'  => $fields['certificate_tpl_id'],
			'certificate_rule'    => $fields['certificate_rule']->value,
			'certificate_min_pct' => $fields['certificate_min_pct'],
		);
		if ( null !== $fields['options'] ) {
			$set['options'] = array() === $fields['options'] ? null : (string) wp_json_encode( $fields['options'] );
		}
		$before = null === $current->starts_at ? null : ( Services::live_session_repo()->next_occurrences( array( $current->id ), self::clock() )[ $current->id ] ?? null );
		if ( $reactivate ) {
			$set['state'] = SessionState::ACTIVE->value;
		}
		if ( $switched ) {
			$set += array(
				'provider_ref' => '',
				'join_url'     => null,
				'host_url'     => null,
			);
			if ( ! $converting ) {
				$set['eroom_post_id'] = null;
			}
		}
		$origin = self::origin( $input, $actor );
		if ( $origin > 0 && $origin !== $current->eroom_post_id ) {
			$set['eroom_post_id'] = $origin;
		}
		if ( null !== $fields['titles'] && ! isset( $pi['topic'] ) && '' !== (string) $fields['title_current'] ) {
			$pi['topic'] = (string) $fields['title_current'];
		}
		$projected = $current->with( $set );
		$result    = $provider->save( $projected, $pi );
		$new_venue = $fields['venue_id'] > 0 && $fields['venue_id'] !== $current->venue_id ? $fields['venue_id'] : 0;
		try {
			$session = Transaction::run(
				function () use ( $id, $placement, $target, $fields, $set, $result, $actor, $moved_in, $section, $new_venue ): Session {
					global $wpdb;
					if ( $new_venue > 0 && ! \RoosterLMS\Venues\VenueService::hold( $new_venue ) ) {
						self::invalid( 'venue_id', 'not_found' );
					}
					$locked = Db::row( 'SELECT id FROM %i WHERE id = %d FOR UPDATE', Db::table( 'live_sessions' ), $id );
					if ( null === $locked ) {
						DomainError::raise( ErrorCode::NOT_FOUND );
					}
					if ( isset( $set['eroom_post_id'] ) ) {
						self::assert_origin_free( (int) $set['eroom_post_id'], $id );
					}
					if ( null !== $fields['org_ids'] ) {
						$set['orgs_only'] = array() === $fields['org_ids'] ? 0 : 1;
						$this->write_orgs( $id, $fields['org_ids'] );
					}
					Db::query( SqlPart::of( 'UPDATE %i SET ', Db::table( 'live_sessions' ) )->add( self::assignments( $set ) )->add( SqlPart::of( ' WHERE id = %d', $id ) ) );
					if ( null !== $fields['titles'] && Placement::LESSON !== $placement ) {
						$this->write_titles( $id, $fields['titles'], $actor );
					}
					if ( $moved_in ) {
						$this->place_lesson( $id, $target['unit_id'], $target['course_id'], $section, $actor );
					}
					$session = $this->store_result( $this->reload( $id ), $result );
					$this->materialise( $session, self::clock(), $result->occurrences );
					return $session;
				}
			);
		} catch ( \Throwable $e ) {
			self::revert_remote( $provider, $current, self::with_result( $projected, $result ), $switched );
			throw $e;
		}
		if ( null !== $old_provider ) {
			$this->remove_remote( $old_provider, $current, $id );
			$session = $this->reload( $id );
		}
		if ( '' !== $lesson_title ) {
			Transaction::after_commit(
				function () use ( $session, $lesson_title ): void {
					$this->rename_lesson( $session, $lesson_title );
				}
			);
		}
		if ( $changed || $switched || $reactivate || $this->resyncing ) {
			$this->sync_cancelled( $session, $this->cancelled_ahead( $session ) );
		}
		$this->changed( $session->id, 'updated' );
		$this->rescheduled( $session, $before, $current );
		return $session;
	}

	public function resync( int $id, Actor $actor ): Session {
		$current = $this->editable( $id, $actor );
		if ( SessionState::ACTIVE !== $current->state ) {
			self::invalid( 'state', 'not_active' );
		}
		$this->resyncing = true;
		try {
			$session = $this->update( $id, array(), $actor );
		} finally {
			$this->resyncing = false;
		}
		do_action( 'rooster_lms_live_session_resynced', $session, $actor );
		return Services::live_session_repo()->get( $id ) ?? $session;
	}

	public function set_option( int $session_id, string $key, $value, Actor $actor ): void {
		$this->set_options( $session_id, array( $key => $value ), $actor );
	}

	public function set_options( int $session_id, array $options, Actor $actor ): void {
		foreach ( array_keys( $options ) as $key ) {
			if ( ! is_string( $key ) || 1 !== preg_match( '/^[a-z][a-z0-9_]{0,63}$/', $key ) || in_array( $key, self::OWN_OPTIONS, true ) ) {
				self::invalid( 'key' );
			}
		}
		$this->editable( $session_id, $actor, true );
		if ( array() !== $options ) {
			$this->note_option( $session_id, $options );
		}
	}

	public function cancel_occurrence( int $occurrence_id, Actor $actor ): Occurrence {
		$o = Services::live_session_repo()->occurrence( $occurrence_id );
		if ( null === $o ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$current = $this->editable( $o->session_id, $actor );
		if ( ! $current->is_active() ) {
			self::invalid( 'state', 'cancelled' );
		}
		if ( $o->is_cancelled() ) {
			return $o;
		}
		if ( '' === $current->rrule ) {
			self::invalid( 'occurrence', 'one_off' );
		}
		$now = self::clock();
		if ( $o->end() <= $now ) {
			self::invalid( 'occurrence', 'ended' );
		}
		Transaction::run(
			function () use ( $o, $now ): void {
			$row = Db::row( 'SELECT options FROM %i WHERE id = %d FOR UPDATE', Db::table( 'live_sessions' ), $o->session_id );
				if ( null === $row ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				$options = json_decode( (string) ( $row['options'] ?? '' ), true );
				$options = is_array( $options ) ? $options : array();
				$starts  = self::starts_ahead( $options[ self::CANCELLED_STARTS ] ?? array(), $now );
				$starts  = array_values( array_unique( array_merge( $starts, array( $o->starts_at ) ) ) );
				sort( $starts );
				$options[ self::CANCELLED_STARTS ] = array_slice( $starts, -Schedule::MAX_OCCURRENCES );
				Db::query( 'UPDATE %i SET state = %d WHERE id = %d', Db::table( 'live_occurrences' ), Occurrence::CANCELLED, $o->id );
				Db::query( 'UPDATE %i SET options = %s, updated_at = %s WHERE id = %d', Db::table( 'live_sessions' ), (string) wp_json_encode( $options ), Transaction::now(), $o->session_id );
			}
		);
		$session   = $this->reload( $o->session_id );
		$cancelled = Services::live_session_repo()->occurrence( $o->id ) ?? $o;
		$this->sync_cancelled( $session, array( $cancelled ) );
		$id         = $o->id;
		$session_id = $session->id;
		Transaction::after_commit(
			static function () use ( $id, $session_id ): void {
				do_action( 'rooster_lms_live_occurrence_cancelled', $id, $session_id );
			}
		);
		self::sessions_changed( array( $session_id ) );
		return $cancelled;
	}

	private function cancelled_ahead( Session $s ): array {
		if ( ! $s->is_active() ) {
			return array();
		}
		$rows = Db::rows( 'SELECT * FROM %i WHERE session_id = %d AND state = %d AND ends_at > %s ORDER BY starts_at LIMIT %d', Db::table( 'live_occurrences' ), $s->id, Occurrence::CANCELLED, SessionRepository::utc( self::clock() ), Schedule::MAX_OCCURRENCES );
		return array_map( array( Occurrence::class, 'from_row' ), $rows );
	}

	private function sync_cancelled( Session $s, array $occurrences ): void {
		$provider = array() === $occurrences || self::eroom_owned( $s ) ? null : Services::live_providers()->for_session( $s );
		if ( ! $provider instanceof OccurrenceSync ) {
			return;
		}
		$failed = array();
		foreach ( $occurrences as $o ) {
			try {
				$provider->cancel_occurrence( $s, $o );
			} catch ( DomainError $e ) {
				$failed[] = $o->starts_at;
				self::log( 'remote occurrence cancel failed for occurrence ' . $o->id, $e );
			}
		}
		$this->note_sync_failed( $s->id, $failed );
	}

	private function sync_moved( int $session_id, array $moved ): void {
		$s        = Services::live_session_repo()->get( $session_id );
		$provider = null === $s || '' === $s->rrule || ! $s->is_active() || self::eroom_owned( $s ) ? null : Services::live_providers()->for_session( $s );
		if ( ! $provider instanceof OccurrenceSync ) {
			return;
		}
		$failed = array();
		foreach ( $moved as $pair ) {
			$o = Services::live_session_repo()->occurrence( $pair[0] );
			if ( null === $o ) {
				continue;
			}
			try {
				$provider->move_occurrence( $s, $o, $pair[1] );
			} catch ( DomainError $e ) {
				$failed[] = $o->starts_at;
				self::log( 'remote occurrence move failed for occurrence ' . $o->id, $e );
			}
		}
		$this->note_sync_failed( $s->id, $failed );
	}

	private function note_sync_failed( int $session_id, array $starts ): void {
		if ( array() === $starts ) {
			return;
		}
		$s      = Services::live_session_repo()->get( $session_id );
		$before = null === $s ? array() : self::starts_ahead( $s->option( self::SYNC_FAILED, array() ), self::clock() );
		$all    = array_values( array_unique( array_merge( $before, $starts ) ) );
		sort( $all );
		$this->note_option( $session_id, array( self::SYNC_FAILED => array_slice( $all, -Schedule::MAX_OCCURRENCES ) ) );
	}

	private static function starts_ahead( $stored, \DateTimeImmutable $now ): array {
		$now_s = SessionRepository::utc( $now );
		$out   = array();
		foreach ( is_array( $stored ) ? $stored : array() as $start ) {
			if ( is_string( $start ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $start ) && $start > $now_s ) {
				$out[] = $start;
			}
		}
		return $out;
	}

	private function rescheduled( Session $session, ?Occurrence $before, ?Session $previous = null ): void {
		if ( null === $before || ! $session->is_active() ) {
			return;
		}
		$after = null === $session->starts_at ? null : ( Services::live_session_repo()->next_occurrences( array( $session->id ), self::clock() )[ $session->id ] ?? null );
		if ( null !== $after && $after->starts_at === $before->starts_at && $after->ends_at === $before->ends_at ) {
			return;
		}
		$id   = $session->id;
		$old  = array( $before->starts_at, $before->ends_at );
		$new  = null === $after ? array( '', '' ) : array( $after->starts_at, $after->ends_at );
		$o_id = null === $after ? 0 : $after->id;
		$series = null !== $previous && '' !== $previous->rrule && '' !== $session->rrule && null !== $previous->starts_local ? array(
			'l' => $previous->starts_local,
			'z' => $previous->timezone,
			'r' => $previous->rrule,
			'd' => $previous->duration_min,
		) : array();
		Transaction::after_commit(
			static function () use ( $id, $old, $new, $o_id, $series ): void {
				do_action( 'rooster_lms_live_session_rescheduled', $id, $old[0], $old[1], $new[0], $new[1], $o_id, $series );
			}
		);
	}

	public function cancel( int $id, Actor $actor ): Session {
		$current = $this->editable( $id, $actor );
		if ( SessionState::CANCELLED === $current->state ) {
			return $current;
		}
		Transaction::run(
			function () use ( $id ): void {
			Db::row( 'SELECT id FROM %i WHERE id = %d FOR UPDATE', Db::table( 'live_sessions' ), $id );
				Db::query( 'UPDATE %i SET state = %d, updated_at = %s WHERE id = %d', Db::table( 'live_sessions' ), SessionState::CANCELLED->value, Transaction::now(), $id );
				Db::query( 'UPDATE %i SET state = %d WHERE session_id = %d AND ends_at > %s', Db::table( 'live_occurrences' ), Occurrence::CANCELLED, $id, SessionRepository::utc( self::clock() ) );
			}
		);
		$provider = Services::live_providers()->for_session( $current );
		if ( null !== $provider ) {
			$this->remove_remote( $provider, $current, $id );
		}
		$session = $this->reload( $id );
		$this->changed( $id, 'cancelled' );
		return $session;
	}

	public function trash( int $id, Actor $actor ): void {
		$current = $this->editable( $id, $actor );
		Transaction::run(
			function () use ( $id, $current ): void {
			Db::row( 'SELECT id FROM %i WHERE id = %d FOR UPDATE', Db::table( 'live_sessions' ), $id );
				Db::query( 'UPDATE %i SET state = %d, updated_at = %s WHERE id = %d', Db::table( 'live_sessions' ), SessionState::TRASHED->value, Transaction::now(), $id );
				Db::query( 'UPDATE %i SET state = %d WHERE session_id = %d AND ends_at > %s', Db::table( 'live_occurrences' ), Occurrence::CANCELLED, $id, SessionRepository::utc( self::clock() ) );
				if ( Placement::LESSON === $current->placement && $current->unit_id > 0 ) {
					foreach ( Services::curriculum_repo()->placements_of_unit( $current->unit_id ) as $placed ) {
						Services::curriculum()->remove_item( (int) $placed['item']->id, Actor::system() );
					}
				}
			}
		);
		Services::live_session_repo()->forget();
		$this->note_option( $id, array( self::TRASHED_FROM => SessionState::CANCELLED === $current->state ? SessionState::CANCELLED->slug() : null ) );
		if ( SessionState::ACTIVE === $current->state ) {
			$provider = Services::live_providers()->for_session( $current );
			if ( null !== $provider ) {
				$this->remove_remote( $provider, $current, $id );
			}
		}
		if ( Placement::LESSON === $current->placement && $current->unit_id > 0 ) {
			foreach ( self::unit_posts( $current->unit_id ) as $post_id ) {
				if ( 'trash' !== get_post_status( $post_id ) ) {
					wp_trash_post( $post_id );
				}
			}
		}
		$this->changed( $id, 'trashed' );
	}

	public function restore( int $id, Actor $actor ): Session {
		$current = $this->editable( $id, $actor, true );
		if ( SessionState::TRASHED !== $current->state ) {
			self::invalid( 'state', 'not_trashed' );
		}
		if ( SessionState::CANCELLED->slug() === $current->option( self::TRASHED_FROM ) ) {
			Transaction::run(
				static function () use ( $id ): void {
				Db::row( 'SELECT id FROM %i WHERE id = %d FOR UPDATE', Db::table( 'live_sessions' ), $id );
					Db::query( 'UPDATE %i SET state = %d, updated_at = %s WHERE id = %d', Db::table( 'live_sessions' ), SessionState::CANCELLED->value, Transaction::now(), $id );
				}
			);
			$this->note_option( $id, array( self::TRASHED_FROM => null ) );
			$this->changed( $id, 'restored' );
			return $this->reload( $id );
		}
		$this->restoring = true;
		try {
			$this->update( $id, array( 'state' => 'active' ), $actor );
		} finally {
			$this->restoring = false;
		}
		$this->note_option( $id, array( self::TRASHED_FROM => null ) );
		return $this->reload( $id );
	}

	public function uses( int $id, bool $lock = false ): array {
		global $wpdb;
		$tail        = $lock ? ' FOR UPDATE' : '';
		$occ         = Db::table( 'live_occurrences' );
		$attendance  = (int) Db::value( SqlPart::of( 'SELECT COUNT(*) FROM %i WHERE occurrence_id IN (SELECT id FROM %i WHERE session_id = %d)', Db::table( 'attendance' ), $occ, $id )->add( $tail ) );
		$invitations = (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE occurrence_id > 0 AND occurrence_id IN (SELECT id FROM %i WHERE session_id = %d)', Db::table( 'invitations' ), $occ, $id );
		$recordings  = (int) Db::value( SqlPart::of( 'SELECT COUNT(*) FROM %i WHERE session_id = %d AND recording_kind > 0', $occ, $id )->add( $tail ) );
		$certs       = Services::certificate_repo()->count_for_session( $id );
		$posts       = Uses::posts_containing( array( 'wp:rooster-lms/live-session', '[rooster_lms_live_session' ), Uses::TITLES_MAX, self::content_regexp( $id ), Uses::widget( 'live-session', Uses::block_needles( 'sessionId', $id ) ) );
		return Uses::of(
			Uses::LIVE_SESSION,
			$id,
			array(
				/* translators: %s: number of attendance marks. */
				Uses::line( sprintf( _n( 'has %s attendance mark', 'has %s attendance marks', $attendance, 'rooster-lms' ), number_format_i18n( $attendance ) ), $attendance ),
				/* translators: %s: number of invitations. */
				Uses::line( sprintf( _n( 'has %s invitation', 'has %s invitations', $invitations, 'rooster-lms' ), number_format_i18n( $invitations ) ), $invitations ),
				/* translators: %s: number of recordings. */
				Uses::line( sprintf( _n( 'has %s recording', 'has %s recordings', $recordings, 'rooster-lms' ), number_format_i18n( $recordings ) ), $recordings ),
				/* translators: %s: number of certificates of attendance. */
				Uses::line( sprintf( _n( 'has %s certificate of attendance', 'has %s certificates of attendance', $certs, 'rooster-lms' ), number_format_i18n( $certs ) ), $certs ),
				Uses::posts_line( $posts ),
			)
		);
	}

	public static function content_regexp( int $id ): string {
		return Uses::block_regexp( 'live-session', 'sessionId', $id ) . '|' . Uses::shortcode_regexp( 'rooster_lms_live_session', 'id', $id );
	}

	public function delete( int $id, Actor $actor ): void {
		if ( $id <= 0 ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$current = $this->editable( $id, $actor, true );
		if ( SessionState::TRASHED !== $current->state ) {
			self::invalid( 'state', 'not_trashed' );
		}
		$name = Services::live_session_repo()->title( $current, Names::default_language() );
		Transaction::run(
			function () use ( $id, $name ): void {
			$row = Db::row( 'SELECT state FROM %i WHERE id = %d FOR UPDATE', Db::table( 'live_sessions' ), $id );
				if ( null === $row ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				if ( SessionState::TRASHED->value !== (int) $row['state'] ) {
					self::invalid( 'state', 'not_trashed' );
				}
				Uses::refuse( $name, $this->uses( $id, true ) );
				\RoosterLMS\Attendance\GuestCheckins::delete_for_session( $id );
				do {
					$gone = Db::query( 'DELETE FROM %i WHERE session_id = %d LIMIT %d', Db::table( 'live_occurrences' ), $id, 1000 );
				} while ( $gone >= 1000 );
				Db::query( 'DELETE FROM %i WHERE session_id = %d', Db::table( 'live_session_orgs' ), $id );
				Db::query( 'DELETE FROM %i WHERE id = %d', Db::table( 'live_sessions' ), $id );
				Uses::deleted( Uses::LIVE_SESSION, $id );
			}
		);
		$this->changed( $id, 'deleted' );
	}

	public function trash_for_unit( int $unit_id ): int {
		$n = 0;
		foreach ( Services::live_session_repo()->for_unit( $unit_id ) as $session ) {
			if ( SessionState::TRASHED === $session->state ) {
				continue;
			}
			$this->trash( $session->id, Actor::system() );
			++$n;
		}
		return $n;
	}

	public function link_eroom( int $post_id, Actor $actor ): Session {
		$session = \RoosterLMS\Live\ERoom\Linker::link( $post_id, $actor );
		self::sessions_changed( array( $session->id ) );
		return $session;
	}

	public function refresh_occurrences( int $session_id, ?\DateTimeImmutable $now = null ): int {
		$now                       = $now ?? self::clock();
		$this->occurrences_touched = 0;
		$inserted                  = (int) Transaction::run(
			function () use ( $session_id, $now ): int {
			$row = Db::row( 'SELECT * FROM %i WHERE id = %d FOR UPDATE', Db::table( 'live_sessions' ), $session_id );
				return null === $row ? 0 : $this->materialise( Session::from_row( $row ), $now, array() );
			}
		);
		if ( $this->occurrences_touched > 0 ) {
			Services::live_session_repo()->forget();
			self::sessions_changed( array( $session_id ) );
		}
		return $inserted;
	}

	public function join_url( Session $s, int $user_id, ?\DateTimeImmutable $now = null ): string {
		if ( $user_id <= 0 || ! $s->is_active() ) {
			return '';
		}
		$visibility = Services::live_visibility();
		if ( ! $visibility->can_edit( $s, $user_id ) ) {
			if ( ! $visibility->can_join( $s, $user_id ) ) {
				return '';
			}
			$now  = $now ?? self::clock();
			$next = Services::live_session_repo()->next_occurrences( array( $s->id ), $now )[ $s->id ] ?? null;
			if ( null === $next || ! $next->live_state( $s->join_before_min, $now )->can_join() ) {
				return '';
			}
		}
		$provider = Services::live_providers()->for_session( $s );
		return null === $provider ? '' : $provider->join_url( $s, $user_id );
	}

	public function host_url( Session $s, int $user_id ): string {
		if ( ! Services::live_visibility()->can_edit( $s, $user_id ) ) {
			return '';
		}
		$provider = Services::live_providers()->for_session( $s );
		return null === $provider ? '' : $provider->host_url( $s );
	}

	private function materialise( Session $s, \DateTimeImmutable $now, array $refs ): int {
		global $wpdb;
		$table = Db::table( 'live_occurrences' );
		$now_s = SessionRepository::utc( $now );
		if ( ! $s->is_active() ) {
			return 0;
		}
		if ( ! $s->is_scheduled() ) {
			Db::query( 'DELETE FROM %i WHERE session_id = %d AND starts_at > %s', $table, $s->id, $now_s );
			return 0;
		}
		$local = (string) $s->starts_local;
		if ( '' === $s->rrule ) {
			$start   = Schedule::utc_of_local( $local, $s->timezone );
			$desired = array(
				array(
					'start' => $start,
					'end'   => $start->modify( '+' . $s->duration_min . ' minutes' ),
				),
			);
			$existing = Db::rows( 'SELECT id, starts_at, ends_at, provider_ref, state, phase, recording_kind FROM %i WHERE session_id = %d', $table, $s->id );
		} else {
			$horizon  = $now->modify( '+' . Schedule::HORIZON_MONTHS . ' months' );
			$desired  = Schedule::occurrences( $local, $s->timezone, $s->duration_min, $s->rrule, $now, $horizon, Schedule::MAX_OCCURRENCES );
			$existing = Db::rows( 'SELECT id, starts_at, ends_at, provider_ref, state, phase, recording_kind FROM %i WHERE session_id = %d AND ends_at > %s', $table, $s->id, $now_s );
		}
		$want = array();
		foreach ( $desired as $occurrence ) {
			$want[ SessionRepository::utc( $occurrence['start'] ) ] = SessionRepository::utc( $occurrence['end'] );
		}
		$have = array();
		$gone = array();
		foreach ( $existing as $row ) {
			$start = (string) $row['starts_at'];
			if ( isset( $want[ $start ] ) ) {
				$have[ $start ] = $row;
			} elseif ( '' === $s->rrule || $start > $now_s ) {
				$gone[ $start ] = $row;
			}
		}
		$in_place = array();
		$replaced = array();
		foreach ( self::moves( array_map( 'strval', array_column( $existing, 'starts_at' ) ), array_map( 'strval', array_keys( $gone ) ), array_map( 'strval', array_keys( array_diff_key( $want, $have ) ) ) ) as $old => $new ) {
			$row = $gone[ $old ];
			if ( $old > $now_s && $new > $now_s && Phase::SCHEDULED->value === (int) $row['phase'] && RecordingKind::NONE->value === (int) $row['recording_kind'] ) {
				$in_place[ $old ] = $new;
			} elseif ( '' === $s->rrule ) {
				$replaced[ (int) $row['id'] ] = $new;
			}
		}
		$remove = array();
		foreach ( $gone as $start => $row ) {
			if ( ! isset( $in_place[ $start ] ) ) {
				$remove[] = (int) $row['id'];
			}
		}
		$one_by_one                 = self::starts_ahead( $s->option( self::CANCELLED_STARTS, array() ), $now );
		$followed                   = $one_by_one;
		$this->occurrences_touched += count( $remove );
		foreach ( array_chunk( $remove, 200 ) as $chunk ) {
			Db::query( 'DELETE FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')', array_merge( array( $table ), $chunk ) );
		}
		$moved = array();
		foreach ( $in_place as $old => $new ) {
			$row   = $gone[ $old ];
			$ref   = mb_substr( (string) ( $refs[ $new ] ?? '' ), 0, self::PROVIDER_REF_MAX );
			$state = Occurrence::SCHEDULED;
			if ( in_array( (string) $old, $followed, true ) ) {
				$state    = Occurrence::CANCELLED;
				$followed = array_values( array_diff( $followed, array( (string) $old ) ) );
				if ( $new > $now_s ) {
					$followed[] = (string) $new;
				}
			}
			Db::query( 'UPDATE %i SET starts_at = %s, ends_at = %s, provider_ref = %s, state = %d WHERE id = %d', $table, $new, $want[ $new ], $ref, $state, (int) $row['id'] );
			$have[ $new ] = array_merge(
				$row,
				array(
					'starts_at'    => $new,
					'ends_at'      => $want[ $new ],
					'provider_ref' => $ref,
					'state'        => $state,
				)
			);
			$moved[]      = array( (int) $row['id'], (int) $row['id'], (string) $old );
		}
		sort( $followed );
		if ( $followed !== $one_by_one || count( $one_by_one ) !== count( (array) $s->option( self::CANCELLED_STARTS, array() ) ) ) {
			$options                           = $s->options;
			$options[ self::CANCELLED_STARTS ] = $followed;
			if ( array() === $followed ) {
				unset( $options[ self::CANCELLED_STARTS ] );
			}
			Db::query( 'UPDATE %i SET options = %s WHERE id = %d', Db::table( 'live_sessions' ), array() === $options ? null : (string) wp_json_encode( $options ), $s->id );
		}
		$this->occurrences_touched += count( $in_place );
		Db::query( 'UPDATE %i SET ends_at = DATE_ADD(starts_at, INTERVAL %d MINUTE) WHERE session_id = %d AND ends_at > %s AND ends_at <> DATE_ADD(starts_at, INTERVAL %d MINUTE)', $table, $s->duration_min, $s->id, '' === $s->rrule ? '1000-01-01 00:00:00' : $now_s, $s->duration_min );
		$revive = array();
		foreach ( $have as $row ) {
			if ( Occurrence::CANCELLED === (int) $row['state'] && (string) $row['ends_at'] > $now_s && ! in_array( (string) $row['starts_at'], $followed, true ) ) {
				$revive[] = (int) $row['id'];
			}
		}
		if ( array() !== $revive ) {
			$this->occurrences_touched += count( $revive );
			Db::query( 'UPDATE %i SET state = %d WHERE id IN (' . implode( ',', array_fill( 0, count( $revive ), '%d' ) ) . ')', array_merge( array( $table, Occurrence::SCHEDULED ), $revive ) );
		}
		foreach ( $have as $start => $row ) {
			if ( isset( $refs[ $start ] ) && (string) $refs[ $start ] !== (string) $row['provider_ref'] ) {
				Db::query( 'UPDATE %i SET provider_ref = %s WHERE id = %d', $table, mb_substr( (string) $refs[ $start ], 0, self::PROVIDER_REF_MAX ), (int) $row['id'] );
				++$this->occurrences_touched;
			}
		}
		$insert = array();
		foreach ( $want as $start => $end ) {
			if ( ! isset( $have[ $start ] ) ) {
				$insert[] = SqlPart::of( '(%d, %s, %s, %s, %d)', $s->id, $start, $end, mb_substr( (string) ( $refs[ $start ] ?? '' ), 0, self::PROVIDER_REF_MAX ), Occurrence::SCHEDULED );
			}
		}
		foreach ( array_chunk( $insert, 100 ) as $chunk ) {
			Db::query( SqlPart::of( 'INSERT INTO %i (session_id, starts_at, ends_at, provider_ref, state) VALUES ', $table )->add( SqlPart::join( ', ', $chunk )->add( ' ON DUPLICATE KEY UPDATE ends_at = VALUES(ends_at), provider_ref = VALUES(provider_ref), state = VALUES(state)' ) ) );
		}
		$this->occurrences_touched += count( $insert );
		foreach ( $replaced as $old_id => $new ) {
			$new_id = (int) Db::value( 'SELECT id FROM %i WHERE session_id = %d AND starts_at = %s', $table, $s->id, $new );
			if ( $new_id > 0 ) {
				Db::query( 'UPDATE %i SET occurrence_id = %d WHERE occurrence_id = %d', Db::table( 'invitations' ), $new_id, $old_id );
				$moved[] = array( $old_id, $new_id, '' );
			}
		}
		if ( array() !== $moved ) {
			$session_id = $s->id;
			Transaction::after_commit(
				function () use ( $moved, $session_id ): void {
					$this->sync_moved( $session_id, array_values( array_map( static fn( array $m ): array => array( $m[1], $m[2] ), array_filter( $moved, static fn( array $m ): bool => '' !== $m[2] ) ) ) );
					foreach ( $moved as $pair ) {
						do_action( 'rooster_lms_live_occurrence_moved', $pair[0], $pair[1], $session_id );
					}
				}
			);
		}
		return count( $insert );
	}

	private static function moves( array $before, array $removed, array $added ): array {
		if ( array() === $removed || array() === $added ) {
			return array();
		}
		sort( $before );
		sort( $removed );
		sort( $added );
		$count = count( $added );
		$at    = array();
		foreach ( $added as $new ) {
			$at[] = (int) strtotime( $new . ' UTC' );
		}
		$position = array_flip( $before );
		$taken    = array();
		$out      = array();
		$from     = 0;
		foreach ( $removed as $old ) {
			$i    = (int) ( $position[ $old ] ?? 0 );
			$prev = $i > 0 ? $before[ $i - 1 ] : '';
			$next = $before[ $i + 1 ] ?? '';
			while ( $from < $count && '' !== $prev && $added[ $from ] <= $prev ) {
				++$from;
			}
			$ts   = (int) strtotime( $old . ' UTC' );
			$best = -1;
			for ( $k = $from; $k < $count && ( '' === $next || $added[ $k ] < $next ); $k++ ) {
				if ( ! isset( $taken[ $k ] ) && ( $best < 0 || abs( $at[ $k ] - $ts ) < abs( $at[ $best ] - $ts ) ) ) {
					$best = $k;
				}
			}
			if ( $best >= 0 ) {
				$taken[ $best ] = true;
				$out[ $old ]    = $added[ $best ];
			}
		}
		return $out;
	}

	private function editable( int $id, Actor $actor, bool $allow_trashed = false ): Session {
		Services::live_session_repo()->forget();
		$session = Services::live_session_repo()->get( $id );
		if ( null === $session || ( SessionState::TRASHED === $session->state && ! $allow_trashed ) ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		if ( ! $actor->is_trusted() && ( Placement::APPOINTMENT === $session->placement || $actor->is_learner() || ! Services::live_visibility()->can_edit( $session, $actor->user_id ) ) ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		return $session;
	}

	private function target( Placement $placement, array $input, Actor $actor, int $except = 0 ): array {
		$visibility = Services::live_visibility();
		if ( Placement::STANDALONE === $placement || Placement::APPOINTMENT === $placement ) {
			if ( ! $actor->is_trusted() && ( Placement::APPOINTMENT === $placement || $actor->is_learner() || ! $visibility->can_edit_standalone( $actor->user_id ) ) ) {
				DomainError::raise( ErrorCode::FORBIDDEN );
			}
			return array(
				'course_id'  => 0,
				'unit_id'    => 0,
				'section_id' => 0,
			);
		}
		$course_id = self::int( $input['course_id'] ?? 0 );
		$unit_id   = 0;
		if ( Placement::ACTIVITY === $placement ) {
			$unit_id = self::int( $input['unit_id'] ?? 0 );
			$unit    = $unit_id > 0 ? ( Services::unit_repo()->get_many( array( $unit_id ) )[ $unit_id ] ?? null ) : null;
			if ( null === $unit ) {
				self::invalid( 'unit_id', 'not_found' );
			}
			if ( UnitType::LIVE === $unit->type || UnitType::QUIZ === $unit->type ) {
				self::invalid( 'unit_id', 'not_a_lesson' );
			}
			$courses = Services::curriculum_repo()->course_ids_for_units( array( $unit_id ) );
			if ( $course_id <= 0 || ! in_array( $course_id, $courses, true ) ) {
				$course_id = (int) ( $courses[0] ?? 0 );
			}
			if ( $course_id <= 0 ) {
				self::invalid( 'unit_id', 'not_placed' );
			}
		} elseif ( self::int( $input['unit_id'] ?? 0 ) > 0 ) {
			$unit_id = self::int( $input['unit_id'] );
			$unit    = Services::unit_repo()->get_many( array( $unit_id ) )[ $unit_id ] ?? null;
			if ( null === $unit ) {
				self::invalid( 'unit_id', 'not_found' );
			}
			if ( UnitType::LIVE !== $unit->type ) {
				self::invalid( 'unit_id', 'not_live' );
			}
			foreach ( Services::live_session_repo()->for_unit( $unit_id ) as $other ) {
				if ( Placement::LESSON === $other->placement && $other->id !== $except ) {
					self::invalid( 'unit_id', 'taken' );
				}
			}
			$courses = Services::curriculum_repo()->course_ids_for_units( array( $unit_id ) );
			if ( $course_id <= 0 || ( array() !== $courses && ! in_array( $course_id, $courses, true ) ) ) {
				$course_id = (int) ( $courses[0] ?? $course_id );
			}
		}
		if ( $course_id <= 0 || null === Services::course_repo()->get( $course_id ) ) {
			self::invalid( 'course_id', 'not_found' );
		}
		if ( ! $actor->is_trusted() && ( $actor->is_learner() || ! $visibility->can_edit_course( $course_id, $actor->user_id ) ) ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		return array(
			'course_id'  => $course_id,
			'unit_id'    => $unit_id,
			'section_id' => max( 0, self::int( $input['section_id'] ?? 0 ) ),
		);
	}

	private function fields( array $input, ?Session $current ): array {
		$has = static fn( string $key ): bool => array_key_exists( $key, $input );

		$provider = $current?->provider ?? ProviderKey::LINK;
		if ( $has( 'provider' ) ) {
			$provider = ProviderKey::from_slug( is_string( $input['provider'] ) ? $input['provider'] : '' ) ?? self::invalid( 'provider' );
		}
		$timezone = $current?->timezone ?? LiveSettings::default_zone();
		if ( $has( 'timezone' ) && '' !== ( is_string( $input['timezone'] ) ? trim( $input['timezone'] ) : '' ) ) {
			$timezone = trim( (string) $input['timezone'] );
		}
		if ( ! Schedule::is_zone( $timezone ) ) {
			self::invalid( 'timezone' );
		}
		$local = $current?->starts_local;
		if ( $has( 'starts_local' ) ) {
			$raw   = is_string( $input['starts_local'] ) ? trim( str_replace( 'T', ' ', $input['starts_local'] ) ) : '';
			$local = '' === $raw ? null : $raw;
			if ( null !== $local ) {
				$parsed = self::parse_local( $local );
				$local  = null === $parsed ? self::invalid( 'starts_local' ) : $parsed;
			}
		}
		$duration = $current?->duration_min ?? self::DURATION_DEFAULT;
		if ( $has( 'duration_min' ) ) {
			$duration = self::int( $input['duration_min'] );
			if ( $duration < 1 || $duration > self::DURATION_MAX ) {
				self::invalid( 'duration_min' );
			}
		}
		$rrule = $current?->rrule ?? '';
		if ( $has( 'rrule' ) ) {
			try {
				$rrule = Rrule::normalise( is_string( $input['rrule'] ) ? $input['rrule'] : '' );
			} catch ( RruleError $e ) {
				self::invalid( 'rrule', $e->reason );
			}
		}
		$join_before = $current?->join_before_min ?? LiveSettings::join_before();
		if ( $has( 'join_before_min' ) ) {
			$join_before = self::int( $input['join_before_min'] );
			if ( $join_before < 0 || $join_before > 1440 ) {
				self::invalid( 'join_before_min' );
			}
		}
		$password = $current?->password ?? '';
		if ( $has( 'password' ) ) {
			$password = is_scalar( $input['password'] ) ? trim( sanitize_text_field( (string) $input['password'] ) ) : '';
			if ( mb_strlen( $password ) > self::PASSWORD_MAX ) {
				self::invalid( 'password' );
			}
		}
		$org_ids = null;
		if ( $has( 'org_ids' ) ) {
			$org_ids = CourseRepository::ids( is_array( $input['org_ids'] ) ? array_map( array( self::class, 'int' ), $input['org_ids'] ) : array() );
			if ( count( $org_ids ) > self::ORGS_MAX || count( Services::org_repo()->get_many( $org_ids ) ) !== count( $org_ids ) ) {
				self::invalid( 'org_ids', 'not_found' );
			}
			sort( $org_ids );
		}
		$titles = self::titles( $input );
		$s1c    = self::s1c_fields( $input, $current, $provider );
		$cert   = self::certificate_fields( $input, $current, $rrule );

		$starts_at = null;
		$ends_at   = null;
		if ( null !== $local ) {
			$first = self::first_occurrence( $local, $timezone, $duration, $rrule );
			if ( null === $first ) {
				self::invalid( 'rrule', 'empty' );
			}
			$local     = substr( Schedule::local_of_utc( $first, $timezone ), 0, 10 ) . substr( $local, 10 );
			$starts_at = SessionRepository::utc( $first );
			$end       = Schedule::series_end( $local, $timezone, $duration, $rrule );
			$ends_at   = null === $end ? null : SessionRepository::utc( $end );
		} elseif ( '' !== $rrule ) {
			self::invalid( 'rrule', 'unscheduled' );
		}
		return array(
			'provider'        => $provider,
			'timezone'        => $timezone,
			'starts_local'    => $local,
			'starts_at'       => $starts_at,
			'ends_at'         => $ends_at,
			'duration_min'    => $duration,
			'rrule'           => $rrule,
			'join_before_min' => $join_before,
			'password'        => $password,
			'org_ids'         => $org_ids,
			'titles'          => $titles['titles'],
			'title_default'   => $titles['default'],
			'title_current'   => $titles['current'],
		) + $s1c + $cert;
	}

	private static function s1c_fields( array $input, ?Session $current, ProviderKey $provider ): array {
		$pi = is_array( $input['provider_input'] ?? null ) ? $input['provider_input'] : array();
		foreach ( array( 'venue_id', 'capacity', 'stream_url', 'studio_url' ) as $key ) {
			if ( ! array_key_exists( $key, $input ) && array_key_exists( $key, $pi ) ) {
				$input[ $key ] = $pi[ $key ];
			}
		}
		$has   = static fn( string $key ): bool => array_key_exists( $key, $input );
		$venue = $current?->venue_id ?? 0;
		if ( $has( 'venue_id' ) ) {
			$venue = self::int( $input['venue_id'] );
			if ( $venue < 0 || ( $venue > 0 && null === Services::venue_repo()->get( $venue ) ) ) {
				self::invalid( 'venue_id', 'not_found' );
			}
		}
		$capacity = $current?->capacity ?? 0;
		if ( $has( 'capacity' ) ) {
			$capacity = self::int( $input['capacity'] );
			if ( $capacity < 0 || $capacity > 1000000 ) {
				self::invalid( 'capacity' );
			}
		}
		$stream = null === $current ? '' : Crypto::open( $current->stream_url_sealed );
		if ( $has( 'stream_url' ) ) {
			$raw    = is_string( $input['stream_url'] ) ? trim( $input['stream_url'] ) : '';
			$stream = '' === $raw ? '' : Lesson\Embed::clean( $raw );
			if ( '' !== $raw && '' === $stream ) {
				self::invalid( 'stream_url', 'host' );
			}
		}
		$studio = null === $current ? '' : Crypto::open( $current->studio_url_sealed );
		if ( $has( 'studio_url' ) ) {
			$raw    = is_string( $input['studio_url'] ) ? trim( $input['studio_url'] ) : '';
			$studio = '' === $raw ? '' : \RoosterLMS\Live\Providers\LinkProvider::clean_url( $raw );
			if ( '' !== $raw && '' === $studio ) {
				self::invalid( 'studio_url', 'https' );
			}
		}
		$in_person = ProviderKey::IN_PERSON === $provider;
		if ( $has( 'delivery' ) && ( is_string( $input['delivery'] ) || is_int( $input['delivery'] ) ) && '' !== (string) $input['delivery'] ) {
			$delivery = is_int( $input['delivery'] ) ? \RoosterLMS\Content\Delivery::tryFrom( $input['delivery'] ) : \RoosterLMS\Content\Delivery::from_slug( (string) $input['delivery'] );
			if ( null === $delivery || \RoosterLMS\Content\Delivery::SELF_PACED === $delivery ) {
				self::invalid( 'delivery' );
			}
		} elseif ( null !== $current && ! $has( 'provider' ) && ! $has( 'venue_id' ) ) {
			$delivery = $current->delivery;
		} else {
			$delivery = $in_person ? \RoosterLMS\Content\Delivery::IN_PERSON : ( $venue > 0 ? \RoosterLMS\Content\Delivery::HYBRID : \RoosterLMS\Content\Delivery::ONLINE );
		}
		$is_in_person = \RoosterLMS\Content\Delivery::IN_PERSON === $delivery;
		if ( $is_in_person !== $in_person ) {
			self::invalid( 'delivery', 'provider' );
		}
		if ( ProviderKey::STREAM === $provider && '' === $stream ) {
			self::invalid( 'stream_url', 'required' );
		}
		$options = null;
		return array(
			'venue_id'   => $venue,
			'delivery'   => $delivery,
			'capacity'   => $capacity,
			'stream_url' => $stream,
			'studio_url' => $studio,
			'options'    => $options,
		);
	}

	private static function certificate_fields( array $input, ?Session $current, string $rrule ): array {
		$template = $current?->certificate_tpl_id;
		if ( array_key_exists( 'certificate_tpl', $input ) ) {
			$raw = $input['certificate_tpl'];
			if ( null === $raw || '' === $raw || false === $raw ) {
				$template = null;
			} elseif ( is_numeric( $raw ) && (int) $raw >= 0 ) {
				$template = (int) $raw;
				if ( $template > 0 && ( PostTypes::CERTIFICATE_TPL !== get_post_type( $template ) || 'trash' === get_post_status( $template ) || CertTemplateKind::ATTENDANCE !== Services::cert_templates()->kind_of( $template ) ) ) {
					self::invalid( 'certificate_tpl' );
				}
			} else {
				self::invalid( 'certificate_tpl' );
			}
		}
		$rule = $current?->certificate_rule ?? CertificateRule::EACH_DATE;
		if ( array_key_exists( 'certificate_rule', $input ) && null !== $input['certificate_rule'] && '' !== $input['certificate_rule'] ) {
			$raw  = $input['certificate_rule'];
			$rule = is_int( $raw ) || ( is_string( $raw ) && ctype_digit( $raw ) ) ? CertificateRule::tryFrom( (int) $raw ) : ( is_string( $raw ) ? CertificateRule::from_slug( $raw ) : null );
			if ( null === $rule ) {
				self::invalid( 'certificate_rule' );
			}
		}
		if ( CertificateRule::SERIES === $rule && null !== $template && '' !== $rrule ) {
			$parsed = Rrule::parse( $rrule );
			if ( null === $parsed || ( null === $parsed->count && null === $parsed->until ) ) {
				self::invalid( 'certificate_rule', 'open_series' );
			}
		}
		$pct = $current?->certificate_min_pct ?? 100;
		if ( array_key_exists( 'certificate_min_pct', $input ) && null !== $input['certificate_min_pct'] && '' !== $input['certificate_min_pct'] ) {
			$pct = self::int( $input['certificate_min_pct'] );
			if ( $pct < 1 || $pct > 100 ) {
				self::invalid( 'certificate_min_pct' );
			}
		}
		return array(
			'certificate_tpl_id'  => $template,
			'certificate_rule'    => $rule,
			'certificate_min_pct' => $pct,
		);
	}

	private static function titles( array $input ): array {
		if ( ! isset( $input['title'] ) && ! isset( $input['titles'] ) ) {
			return array(
				'titles'  => null,
				'default' => null,
				'current' => null,
			);
		}
		$current = Language::normalize( Switcher::current() );
		$default = Language::normalize( Providers::current()->default_language() );
		$clean   = static fn( $v ): string => is_scalar( $v ) ? mb_substr( trim( sanitize_text_field( (string) $v ) ), 0, self::TITLE_MAX ) : '';
		$out     = array();
		if ( is_array( $input['titles'] ?? null ) ) {
			foreach ( $input['titles'] as $lang => $value ) {
				$lang = Language::normalize( (string) $lang );
				if ( '' !== $lang ) {
					$out[ $lang ] = $clean( $value );
				}
			}
		}
		if ( isset( $input['title'] ) && '' !== $current ) {
			$out[ $current ] = $clean( $input['title'] );
		}
		if ( '' !== $default && '' === ( $out[ $default ] ?? '' ) ) {
			foreach ( $out as $value ) {
				if ( '' !== $value ) {
					$out[ $default ] = $value;
					break;
				}
			}
		}
		$first = '';
		foreach ( $out as $value ) {
			if ( '' !== $value ) {
				$first = $value;
				break;
			}
		}
		return array(
			'titles'  => $out,
			'default' => '' !== ( $out[ $default ] ?? '' ) ? $out[ $default ] : $first,
			'current' => '' !== ( $out[ $current ] ?? '' ) ? $out[ $current ] : $first,
		);
	}

	private function write_titles( int $id, array $titles, Actor $actor ): void {
		$default = Language::normalize( Providers::current()->default_language() );
		$base    = (string) ( $titles[ $default ] ?? '' );
		if ( '' !== $base ) {
			$previous = (string) ( Services::strings()->get_many( TextObject::LIVE_SESSION, array( $id ), 'title', $default )[ $id ] ?? '' );
			Services::strings()->set( TextObject::LIVE_SESSION, $id, 'title', $default, $base, $actor );
			Services::strings()->register( TextObject::LIVE_SESSION, $id, $base, '', $previous );
		} else {
			$base = (string) ( Services::strings()->get_many( TextObject::LIVE_SESSION, array( $id ), 'title', $default )[ $id ] ?? '' );
		}
		foreach ( $titles as $lang => $value ) {
			if ( $lang !== $default && '' !== $value && '' !== $base ) {
				Services::strings()->import_translation( TextObject::LIVE_SESSION, $id, $base, (string) $lang, $value, true );
			}
		}
		Services::live_session_repo()->forget();
	}

	private function write_orgs( int $id, array $org_ids ): void {
		global $wpdb;
		Db::query( 'DELETE FROM %i WHERE session_id = %d', Db::table( 'live_session_orgs' ), $id );
		if ( array() !== $org_ids ) {
			$values = array();
			foreach ( $org_ids as $org_id ) {
				$values[] = SqlPart::of( '(%d, %d)', $id, $org_id );
			}
			Db::query( SqlPart::of( 'INSERT INTO %i (session_id, org_id) VALUES ', Db::table( 'live_session_orgs' ) )->add( SqlPart::join( ', ', $values ) ) );
		}
		Services::live_session_repo()->forget();
	}

	private function store_result( Session $s, ProviderResult $result ): Session {
		global $wpdb;
		if ( $result->eroom_post_id > 0 && $result->eroom_post_id !== $s->eroom_post_id ) {
			$other = (int) Db::value( 'SELECT id FROM %i WHERE eroom_post_id = %d AND id <> %d LIMIT 1', Db::table( 'live_sessions' ), $result->eroom_post_id, $s->id );
			if ( $other > 0 ) {
				self::invalid( 'eroom_post_id', 'taken' );
			}
		}
		$options = array_merge( $s->options, $result->options );
		$error   = $options[ self::SYNC_ERROR ] ?? null;
		if ( null !== $error && ( ! is_array( $error ) || (string) ( $error['provider'] ?? '' ) !== $s->provider->slug() ) ) {
			unset( $options[ self::SYNC_ERROR ] );
		}
		$set = array(
			'provider_ref'  => mb_substr( $result->provider_ref, 0, self::PROVIDER_REF_MAX ),
			'eroom_post_id' => self::eroom_post_of( $s, $result ),
			'join_url'      => '' === $result->join_url ? null : $result->join_url,
			'host_url'      => '' === $result->host_url ? null : Crypto::seal( $result->host_url ),
			'options'       => array() === $options ? null : (string) wp_json_encode( $options ),
		);
		if ( null !== $result->password ) {
			$set['password'] = mb_substr( $result->password, 0, self::PASSWORD_MAX );
		}
		Db::query( SqlPart::of( 'UPDATE %i SET ', Db::table( 'live_sessions' ) )->add( self::assignments( $set ) )->add( SqlPart::of( ' WHERE id = %d', $s->id ) ) );
		return $this->reload( $s->id );
	}

	private function reload( int $id ): Session {
		$repo = Services::live_session_repo();
		$repo->forget();
		$session = $repo->get( $id );
		if ( null === $session ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		return $session;
	}

	private function place_lesson( int $session_id, int $unit_id, int $course_id, int $section_id, Actor $actor ): void {
		$map  = Services::curriculum()->add_units( $course_id, array( $unit_id ), $section_id > 0 ? $section_id : null, $actor );
		$item = (int) ( $map[ $unit_id ] ?? 0 );
		if ( $item > 0 ) {
			Services::curriculum()->set_item_flags( $item, false, null, $actor );
		}
		Services::courses()->set_unit_settings( $unit_id, array( 'session_id' => $session_id ), Actor::system() );
	}

	private function create_live_unit( string $title, int $course_id, Actor $actor ): array {
		$course  = Services::course_repo()->get( $course_id );
		$author  = $actor->user_id > 0 ? $actor->user_id : (int) get_post_field( 'post_author', (int) $course?->home_post_id );
		$post_id = wp_insert_post(
			wp_slash(
				array(
					'post_type'    => PostTypes::LESSON,
					'post_status'  => 'publish',
					'post_title'   => $title,
					'post_content' => '',
					'post_author'  => $author,
				)
			),
			true
		);
		if ( is_wp_error( $post_id ) || (int) $post_id <= 0 ) {
			self::invalid( 'title', 'lesson' );
		}
		$post_id = (int) $post_id;
		try {
			$unit_id = Services::courses()->ensure_unit_for_post( $post_id );
			if ( $unit_id <= 0 ) {
				self::invalid( 'title', 'lesson' );
			}
			Services::courses()->sync_post_state( $post_id );
			Services::courses()->set_unit_type( $unit_id, UnitType::LIVE, Actor::system() );
		} catch ( \Throwable $e ) {
			wp_delete_post( $post_id, true );
			throw $e;
		}
		return array( $post_id, $unit_id );
	}

	private function rename_lesson( Session $s, string $title ): void {
		$unit = $s->unit_id > 0 ? ( Services::unit_repo()->get_many( array( $s->unit_id ) )[ $s->unit_id ] ?? null ) : null;
		$post = (int) ( $unit?->home_post_id ?? 0 );
		if ( $post > 0 && (string) get_post_field( 'post_title', $post, 'raw' ) !== $title ) {
			wp_update_post(
				wp_slash(
					array(
						'ID'         => $post,
						'post_title' => $title,
					)
				)
			);
			Services::posts()->forget();
			Services::live_session_repo()->forget();
		}
	}

	private static function unit_posts( int $unit_id ): array {
		return array_map( 'intval', Db::col( 'SELECT post_id FROM %i WHERE object_type = %d AND object_id = %d ORDER BY post_id', Db::table( 'object_posts' ), ObjectType::UNIT->value, $unit_id ) );
	}

	private static function check_recurrence( Provider $provider, string $rrule ): void {
		if ( '' !== $rrule && ! $provider->supports( Provider::RECURRENCE ) && ! \RoosterLMS\Live\ERoom\Linker::linking() ) {
			self::invalid( 'rrule', 'provider' );
		}
	}

	private static function first_occurrence( string $local, string $tz, int $duration, string $rrule ): ?\DateTimeImmutable {
		$start = Schedule::utc_of_local( $local, $tz );
		if ( '' === $rrule ) {
			return $start;
		}
		$found = Schedule::occurrences( $local, $tz, $duration, $rrule, $start->modify( '-1 day' ), $start->modify( '+' . self::FIRST_WITHIN_YEARS . ' years' ), 1 );
		return $found[0]['start'] ?? null;
	}

	private static function parse_local( string $local ): ?string {
		if ( ! Schedule::is_local( $local ) ) {
			return null;
		}
		return 16 === strlen( $local ) ? $local . ':00' : $local;
	}

	private static function values( array $row ): SqlPart {
		global $wpdb;
		$out = array();
		foreach ( $row as $value ) {
			$out[] = null === $value ? SqlPart::of( 'NULL' ) : ( is_int( $value ) ? SqlPart::of( '%d', $value ) : SqlPart::of( '%s', $value ) );
		}
		return SqlPart::join( ', ', $out );
	}

	private static function assignments( array $set ): SqlPart {
		global $wpdb;
		$out = array();
		foreach ( $set as $column => $value ) {
			$out[] = SqlPart::of( $column . ' = ' )->add( null === $value ? SqlPart::of( 'NULL' ) : ( is_int( $value ) ? SqlPart::of( '%d', $value ) : SqlPart::of( '%s', $value ) ) );
		}
		return SqlPart::join( ', ', $out );
	}

	private function changed( int $id, string $change ): void {
		Services::live_session_repo()->forget();
		Transaction::after_commit(
			static function () use ( $id, $change ): void {
				do_action( 'rooster_lms_live_session_changed', $id, $change );
			}
		);
		self::sessions_changed( array( $id ) );
	}

	public static function sessions_changed( array $ids ): void {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( array() === $ids ) {
			return;
		}
		Transaction::after_commit(
			static function () use ( $ids ): void {
				do_action( 'rooster_lms_live_sessions_changed', $ids );
			}
		);
	}

	private static function provider_input( array $input, Actor $actor ): array {
		$pi = is_array( $input['provider_input'] ?? null ) ? $input['provider_input'] : array();
		if ( $actor->is_trusted() ) {
			return $pi;
		}
		foreach ( self::ADOPT_KEYS as $key ) {
			unset( $pi[ $key ] );
		}
		foreach ( $pi as $sub => $value ) {
			if ( is_array( $value ) ) {
				foreach ( self::ADOPT_KEYS as $key ) {
					unset( $value[ $key ] );
				}
				$pi[ $sub ] = $value;
			}
		}
		return $pi;
	}

	private static function adopts( array $pi, Actor $actor, ProviderKey $provider ): bool {
		if ( ProviderKey::EROOM === $provider && ( \RoosterLMS\Live\ERoom\Linker::linking() || ( $actor->is_trusted() && ( self::int( $pi['eroom_post_id'] ?? 0 ) > 0 || self::int( $pi['eroom']['eroom_post_id'] ?? 0 ) > 0 ) ) ) ) {
			return true;
		}
		return $actor->is_trusted() && ( is_array( $pi['existing'] ?? null ) || is_array( $pi[ $provider->slug() ]['existing'] ?? null ) );
	}

	public static function converting( callable $work ) {
		++self::$converting;
		try {
			return $work();
		} finally {
			--self::$converting;
		}
	}

	public static function is_converting(): bool {
		return self::$converting > 0;
	}

	private static function origin( array $input, Actor $actor ): int {
		return $actor->is_trusted() ? max( 0, self::int( $input['eroom_post_id'] ?? 0 ) ) : 0;
	}

	private static function assert_origin_free( int $post_id, int $except ): void {
		$other = (int) Db::value( 'SELECT id FROM %i WHERE eroom_post_id = %d AND id <> %d LIMIT 1', Db::table( 'live_sessions' ), $post_id, $except );
		if ( $other > 0 ) {
			self::invalid( 'eroom_post_id', 'taken' );
		}
	}

	private static function eroom_post_of( Session $s, ProviderResult $result ): ?int {
		if ( $result->eroom_post_id > 0 ) {
			return $result->eroom_post_id;
		}
		return ProviderKey::EROOM !== $s->provider && $s->eroom_post_id > 0 ? $s->eroom_post_id : null;
	}

	private static function finite( array $fields ): array {
		if ( '' === $fields['rrule'] || null === $fields['starts_local'] || ! in_array( $fields['provider'], array( ProviderKey::ZOOM, ProviderKey::EROOM ), true ) ) {
			return $fields;
		}
		$rule = Rrule::parse( $fields['rrule'] );
		if ( null === $rule || $rule->is_finite() ) {
			return $fields;
		}
		$fields['rrule']   = Rrule::create( $rule->freq, $rule->interval, $rule->weekdays, $rule->month_day, $rule->month_week, ZoomProvider::MAX_END_TIMES, null )->build();
		$end               = Schedule::series_end( (string) $fields['starts_local'], $fields['timezone'], $fields['duration_min'], $fields['rrule'] );
		$fields['ends_at'] = null === $end ? null : SessionRepository::utc( $end );
		return $fields;
	}

	public static function eroom_owned( Session $s ): bool {
		return ProviderKey::EROOM === $s->provider && $s->eroom_post_id > 0 && ERoomProvider::OWNER_ROOSTER !== $s->option( ERoomProvider::OWNER );
	}

	private static function meeting_changed( Session $current, array $fields ): bool {
		return $fields['timezone'] !== $current->timezone
			|| $fields['starts_local'] !== $current->starts_local
			|| $fields['duration_min'] !== $current->duration_min
			|| $fields['rrule'] !== $current->rrule
			|| $fields['password'] !== $current->password;
	}

	private static function with_result( Session $s, ProviderResult $result ): Session {
		return $s->with(
			array(
				'provider_ref'  => $result->provider_ref,
				'eroom_post_id' => self::eroom_post_of( $s, $result ),
				'options'       => (string) wp_json_encode( array_merge( $s->options, $result->options ) ),
			)
		);
	}

	private static function undo_remote( Provider $provider, Session $made ): void {
		try {
			$provider->delete( $made );
		} catch ( \Throwable $e ) {
			self::log( 'remote undo failed for session ' . $made->id, $e );
		}
	}

	private static function revert_remote( Provider $provider, Session $current, Session $made, bool $switched ): void {
		$created = $switched || $made->provider_ref !== $current->provider_ref || $made->eroom_post_id !== $current->eroom_post_id;
		if ( $created ) {
			self::undo_remote( $provider, $made );
			return;
		}
		try {
			$provider->save( $current, array() );
		} catch ( \Throwable $e ) {
			self::log( 'remote revert failed for session ' . $current->id, $e );
		}
	}

	private function remove_remote( Provider $provider, Session $s, int $id ): void {
		$failed = false;
		if ( ProviderKey::ZOOM === $s->provider && '' !== $s->provider_ref && ! $provider->available() ) {
			$failed = true;
		} else {
			try {
				$provider->delete( $s );
			} catch ( DomainError $e ) {
				$failed = true;
				self::log( 'remote clean-up failed for session ' . $s->id, $e );
			}
		}
		if ( $failed ) {
			$this->note_option(
				$id,
				array(
					'remote_cleanup_failed' => true,
					'remote_cleanup_ref'    => $s->provider_ref,
				)
			);
		}
	}

	private function note_option( int $id, array $options ): void {
		Transaction::run(
			function () use ( $id, $options ): void {
			$row = Db::row( 'SELECT options FROM %i WHERE id = %d FOR UPDATE', Db::table( 'live_sessions' ), $id );
				if ( null === $row ) {
					return;
				}
				$stored = json_decode( (string) ( $row['options'] ?? '' ), true );
				$merged = array_merge( is_array( $stored ) ? $stored : array(), $options );
				foreach ( $options as $key => $value ) {
					if ( null === $value ) {
						unset( $merged[ $key ] );
					}
				}
				if ( array() === $merged ) {
					Db::query( 'UPDATE %i SET options = NULL WHERE id = %d', Db::table( 'live_sessions' ), $id );
					return;
				}
				Db::query( 'UPDATE %i SET options = %s WHERE id = %d', Db::table( 'live_sessions' ), (string) wp_json_encode( $merged ), $id );
			}
		);
		Services::live_session_repo()->forget();
	}

	private function discard( Session $s, int $post_id ): void {
		try {
			Transaction::run(
				function () use ( $s, $post_id ): void {
				foreach ( array( 'live_occurrences', 'live_session_orgs' ) as $table ) {
						Db::query( 'DELETE FROM %i WHERE session_id = %d', Db::table( $table ), $s->id );
					}
					Db::query( 'DELETE FROM %i WHERE id = %d', Db::table( 'live_sessions' ), $s->id );
					if ( $post_id > 0 && $s->unit_id > 0 ) {
						foreach ( Services::curriculum_repo()->placements_of_unit( $s->unit_id ) as $placed ) {
							Services::curriculum()->remove_item( (int) $placed['item']->id, Actor::system() );
						}
					}
				}
			);
			Services::strings()->delete_objects( TextObject::LIVE_SESSION, array( $s->id ) );
		} catch ( \Throwable $e ) {
			self::log( 'discard failed for session ' . $s->id, $e );
		}
		Services::live_session_repo()->forget();
		if ( $post_id > 0 ) {
			wp_delete_post( $post_id, true );
		}
	}

	public static function log( string $what, \Throwable $e ): void {
		$code = $e instanceof DomainError ? $e->error->value . ( is_string( $e->data['reason'] ?? null ) ? '/' . $e->data['reason'] : '' ) : get_class( $e );
		error_log( 'rooster-lms: live ' . $what . ', ' . $code ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- operational log line, IDs and codes only (P10).
	}

	private static function int( $value ): int {
		return is_numeric( $value ) ? (int) $value : 0;
	}

	private static function invalid( string $field, string $reason = '' ): never {
		DomainError::raise(
			ErrorCode::INVALID,
			'' === $reason ? array( 'field' => $field ) : array(
				'field'  => $field,
				'reason' => $reason,
			)
		);
	}

	private static function clock(): \DateTimeImmutable {
		return new \DateTimeImmutable( '@' . Clock::timestamp() );
	}
}

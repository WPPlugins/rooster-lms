<?php

namespace RoosterLMS\Import\MasterStudy\Steps;

use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\UnitType;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\MasterStudy\Group;
use RoosterLMS\Import\MasterStudy\Reader;
use RoosterLMS\Import\MasterStudy\Site;
use RoosterLMS\Import\StepCount;
use RoosterLMS\Live\ERoom\ERoom;
use RoosterLMS\Import\ERoom\Mapper;
use RoosterLMS\Import\ERoom\Meeting;
use RoosterLMS\Import\ERoom\Reader as MeetingReader;
use RoosterLMS\Import\ERoom\Snapshot;
use RoosterLMS\Live\Placement;
use RoosterLMS\Live\Session;
use RoosterLMS\Live\SessionService;
use RoosterLMS\Live\SessionState;

defined( 'ABSPATH' ) || exit;

final class LiveSessionsStep extends BaseStep {

	public const ZOOM_LESSON = 'zoom_conference';

	public const STREAM_LESSON = 'stream';

	public const STREAM_META = array( 'type', 'lesson_stream_url', 'stream_start_date', 'stream_start_time', 'stream_end_date', 'stream_end_time', 'timezone' );

	public const LESSON_META = array( 'type', 'stream_start_date', 'stream_start_time', 'timezone', 'stm_password', 'meeting_created', 'duration' );

	public function key(): string {
		return 'live_sessions';
	}

	public function count( ImportContext $c ): StepCount {
		$groups  = $this->zoom_groups();
		$entries = $this->entries( 'live_lesson', array_map( static fn( Group $g ): string => (string) $g->home, $groups ) );
		$out     = array(
			'create'    => 0,
			'unchanged' => 0,
			'zoom'      => 0,
			'meet'      => 0,
			'teams'     => 0,
			'link'      => 0,
			'convert'   => 0,
			'skipped'   => 0,
			'gone'      => 0,
			'stream'    => 0,
		);
		$meta    = Reader::post_meta( array_map( static fn( Group $g ): int => $g->home, $groups ), array_unique( array_merge( self::LESSON_META, self::STREAM_META ) ) );
		$user    = self::user( $c );
		foreach ( $groups as $group ) {
			++$out[ isset( $entries[ (string) $group->home ] ) ? 'unchanged' : 'create' ];
			$lesson = $meta[ $group->home ] ?? array();
			if ( self::STREAM_LESSON === Reader::str( $lesson['type'] ?? '' ) ) {
				$counted = null === self::stream_plan( $lesson, '' ) ? 'skipped' : 'stream';
				++$out[ $counted ];
				continue;
			}
			$meeting = self::meeting_of( $lesson );
			$plan    = self::plan( $lesson, $meeting, ERoom::active(), MeetingReader::site_zone(), '', $user );
			if ( null === $plan ) {
				++$out[ null === $meeting && Reader::int( $lesson['meeting_created'] ?? 0 ) > 0 ? 'gone' : 'skipped' ];
				continue;
			}
			++$out[ $plan['mode'] ];
			$linked = null === $meeting ? null : Services::live_session_repo()->by_eroom_post( $meeting->post_id );
			if ( null !== $linked && \RoosterLMS\Live\ProviderKey::EROOM === $linked->provider ) {
				++$out['convert'];
			}
		}
		return new StepCount( count( $groups ), $out );
	}

	private static function user( ImportContext $c ): int {
		return max( 0, $c->run->actor_id );
	}

	public function batch( ImportContext $c, string $after, int $limit, float $deadline ): ?string {
		if ( $c->dry_run ) {
			return null;
		}
		$page = Site::page( $this->zoom_groups(), $after, min( $limit, 25 ) );
		if ( array() === $page ) {
			return null;
		}
		$meta  = Reader::post_meta( array_map( static fn( Group $g ): int => $g->home, $page ), array_unique( array_merge( self::LESSON_META, self::STREAM_META ) ) );
		$units = Site::objects_of( ObjectType::UNIT, array_map( static fn( Group $g ): int => $g->home, $page ) );
		$sum   = array();
		$last  = null;
		foreach ( $page as $group ) {
			if ( null !== $last && ! self::in_time( $deadline ) ) {
				break;
			}
			$last    = $group->home;
			$key     = (string) $group->home;
			$lesson  = $meta[ $group->home ] ?? array();
			$stream  = self::STREAM_LESSON === Reader::str( $lesson['type'] ?? '' );
			$meeting = $stream ? null : self::meeting_of( $lesson );
			$title   = (string) get_post_field( 'post_title', $group->home, 'raw' );
			$plan    = $stream
				? self::stream_plan( $lesson, $title )
				: self::plan( $lesson, $meeting, ERoom::active(), MeetingReader::site_zone(), $title, self::user( $c ) );
			$unit_id = $units[ $group->home ] ?? 0;
			if ( null === $plan || 0 === $unit_id ) {
				$check = 'lesson_not_imported';
				if ( null === $plan && $stream ) {
					$check = 'stream_lesson_without_url';
				} elseif ( null === $plan ) {
					$check = null === $meeting && Reader::int( $lesson['meeting_created'] ?? 0 ) > 0 ? 'zoom_lesson_meeting_gone' : 'zoom_lesson_without_meeting';
				}
				$this->finding( $c, $check, ImportObject::POST, $group->home, 'zoom_lesson_meeting_gone' === $check ? array( 'meeting' => Reader::int( $lesson['meeting_created'] ?? 0 ) ) : array() );
				$sum['skipped'] = ( $sum['skipped'] ?? 0 ) + 1;
				continue;
			}
			if ( '' !== $plan['note'] ) {
				$this->finding( $c, $plan['note'], ImportObject::POST, $group->home );
			}
			$checksum = self::checksum( array( $plan, $unit_id ) );
			$entry    = $this->entry( 'live_lesson', $key );
			$existing = null === $entry ? null : Services::live_session_repo()->get( $entry->object_id );
			if ( null !== $existing && $entry->checksum === $checksum ) {
				$sum['unchanged'] = ( $sum['unchanged'] ?? 0 ) + 1;
				continue;
			}
			$shared = $stream ? null : self::placed_elsewhere( (int) ( $plan['input']['eroom_post_id'] ?? 0 ), $unit_id, $existing?->id ?? 0 );
			if ( null !== $shared ) {
				$this->finding(
					$c,
					'eroom_meeting_shared',
					ImportObject::POST,
					$group->home,
					array(
						'eroom_post' => (int) $plan['input']['eroom_post_id'],
						'session'    => $shared->id,
						'unit'       => $shared->unit_id,
					)
				);
				$sum['skipped'] = ( $sum['skipped'] ?? 0 ) + 1;
				continue;
			}
			try {
				$this->place( $c, $key, $unit_id, $plan, $checksum, $existing?->id ?? 0, $entry );
			} catch ( DomainError $e ) {
				$this->finding(
					$c,
					'live_session_refused',
					ImportObject::POST,
					$group->home,
					array_filter(
						array(
							'code'   => $e->error->value,
							'field'  => is_string( $e->data['field'] ?? null ) ? $e->data['field'] : '',
							'reason' => is_string( $e->data['reason'] ?? null ) ? $e->data['reason'] : '',
						)
					)
				);
				$sum['skipped'] = ( $sum['skipped'] ?? 0 ) + 1;
				continue;
			}
			$out         = null === $entry ? 'created' : 'updated';
			$sum[ $out ] = ( $sum[ $out ] ?? 0 ) + 1;
		}
		$this->totals( $c, $sum );
		return null === $last ? null : (string) $last;
	}

	public function finalise( ImportContext $c, array $cursor, float $deadline ): ?array {
		return null;
	}

	public function undo( ImportContext $c, array $cursor, float $deadline ): ?array {
		return $this->walk(
			$c,
			ImportObject::LIVE_SESSION,
			$cursor,
			$deadline,
			static function ( array $entries ): array {
				$delete  = array();
				$restore = array();
				$units   = array();
				$done    = array();
				foreach ( $entries as $entry ) {
					$done[] = $entry->object_id;
					if ( LedgerMode::EXTERNAL !== $entry->mode ) {
						$delete[] = $entry->object_id;
					} elseif ( 'live_lesson' === $entry->source_type && is_array( $entry->prev['snapshot'] ?? null ) ) {
						Snapshot::restore( $entry->object_id, $entry->prev['snapshot'] );
						$restore[ $entry->object_id ] = null;
					} elseif ( 'live_lesson' === $entry->source_type && is_array( $entry->prev['session'] ?? null ) ) {
						$restore[ $entry->object_id ] = $entry->prev['session'];
					}
					if ( 'live_lesson' === $entry->source_type && isset( $entry->prev['unit_id'], $entry->prev['unit_type'] ) ) {
						$units[ (int) $entry->prev['unit_id'] ] = (int) $entry->prev['unit_type'];
					}
				}
				self::delete_sessions( $delete );
				self::restore_sessions( array_filter( $restore ) );
				self::restore_units( $units );
				SessionService::sessions_changed( array_merge( $delete, array_keys( $restore ) ) );
				return $done;
			},
			100
		);
	}

	public static function plan( array $lesson, ?Meeting $meeting, bool $eroom_active, string $site_zone, string $title, int $user_id = 0 ): ?array {
		unset( $eroom_active );
		if ( null === $meeting ) {
			return null;
		}
		$linked  = Services::live_session_repo()->by_eroom_post( $meeting->post_id );
		$adopted = null !== $linked && in_array( $linked->provider, array( \RoosterLMS\Live\ProviderKey::MEET, \RoosterLMS\Live\ProviderKey::TEAMS ), true ) ? $linked->provider->slug() : '';
		$mapped  = Mapper::plan( $meeting, $user_id, $adopted );
		if ( null === $mapped ) {
			return null;
		}
		$zone     = MeetingReader::zone_of( $lesson['timezone'] ?? null, $meeting->timezone );
		$local    = MeetingReader::combine( $lesson['stream_start_date'] ?? null, $lesson['stream_start_time'] ?? null, $zone );
		$password = is_string( $lesson['stm_password'] ?? null ) && '' !== trim( $lesson['stm_password'] ) ? trim( $lesson['stm_password'] ) : $meeting->password;
		$input    = $mapped['input'];
		if ( $meeting->is_scheduled() ) {
			$input['timezone']     = $meeting->timezone;
			$input['starts_local'] = (string) $meeting->starts_local;
			$input['rrule']        = $meeting->rrule;
		} else {
			$input['timezone']     = $zone;
			$input['starts_local'] = $local ?? '';
			$input['rrule']        = '';
		}
		$input['title']        = $title;
		$input['duration_min'] = MeetingReader::duration_of( $lesson['duration'] ?? null, $meeting->duration_min );
		$input['password']     = substr( $password, 0, 64 );
		if ( 'zoom' === $mapped['mode'] && is_array( $input['provider_input']['zoom'] ?? null ) ) {
			$input['provider_input'] = $input['provider_input']['zoom'];
		}
		unset( $site_zone );
		return array(
			'mode'  => $mapped['mode'],
			'note'  => $mapped['note'],
			'input' => $input,
		);
	}

	public static function stream_plan( array $lesson, string $title ): ?array {
		$url = Reader::str( $lesson['lesson_stream_url'] ?? '' );
		if ( '' === $url ) {
			return null;
		}
		$zone     = MeetingReader::zone_of( $lesson['timezone'] ?? null, MeetingReader::site_zone() );
		$start    = MeetingReader::combine( $lesson['stream_start_date'] ?? null, $lesson['stream_start_time'] ?? null, $zone );
		$end      = MeetingReader::combine( $lesson['stream_end_date'] ?? null, $lesson['stream_end_time'] ?? null, $zone );
		$duration = 60;
		if ( null !== $start && null !== $end ) {
			$minutes = (int) round( ( strtotime( $end . ' UTC' ) - strtotime( $start . ' UTC' ) ) / 60 );
			if ( $minutes >= 1 && $minutes <= 1440 ) {
				$duration = $minutes;
			}
		}
		return array(
			'mode'  => 'stream',
			'note'  => null === $end ? 'stream_without_end' : '',
			'input' => array(
				'title'        => '' !== $title ? mb_substr( $title, 0, 190 ) : __( 'Live session', 'rooster-lms' ),
				'provider'     => \RoosterLMS\Live\ProviderKey::STREAM->slug(),
				'stream_url'   => $url,
				'timezone'     => $zone,
				'starts_local' => $start ?? '',
				'duration_min' => $duration,
				'rrule'        => '',
			),
		);
	}

	public static function meeting_of( array $lesson ): ?Meeting {
		$post_id = Reader::int( $lesson['meeting_created'] ?? 0 );
		if ( $post_id <= 0 ) {
			return null;
		}
		$meeting = MeetingReader::read( $post_id );
		return null !== $meeting && ( ERoom::is_type( $meeting->post_type ) || ERoom::MS_MEETING === $meeting->post_type ) ? $meeting : null;
	}

	private static function placed_elsewhere( int $eroom_post, int $unit_id, int $own ): ?Session {
		$linked = Services::live_session_repo()->by_eroom_post( $eroom_post );
		if ( null === $linked || $linked->id === $own || SessionState::TRASHED === $linked->state ) {
			return null;
		}
		return Placement::LESSON === $linked->placement && $linked->unit_id > 0 && $linked->unit_id !== $unit_id ? $linked : null;
	}

	private function place( ImportContext $c, string $key, int $unit_id, array $plan, string $checksum, int $session_id, ?LedgerEntry $entry ): void {
		$prev = $entry?->prev;
		$mode = $entry->mode ?? LedgerMode::COPIED;
		Transaction::run(
			function () use ( $c, $key, $unit_id, $plan, $checksum, $session_id, $prev, $mode ): void {
			$old = (int) Db::value( 'SELECT unit_type FROM %i WHERE id = %d FOR UPDATE', Db::table( 'units' ), $unit_id );
				if ( UnitType::LIVE->value !== $old ) {
					Db::query( 'UPDATE %i SET unit_type = %d, updated_at = %s WHERE id = %d', Db::table( 'units' ), UnitType::LIVE->value, Transaction::now(), $unit_id );
				}
				$prev  ??= array(
					'unit_id'   => $unit_id,
					'unit_type' => $old,
				);
				$input   = $plan['input'] + array(
					'placement' => Placement::LESSON->slug(),
					'unit_id'   => $unit_id,
				);
				$service = Services::live_sessions();
				if ( 0 === $session_id && (int) ( $plan['input']['eroom_post_id'] ?? 0 ) > 0 ) {
					$linked = Services::live_session_repo()->by_eroom_post( (int) $plan['input']['eroom_post_id'] );
					if ( null !== $linked ) {
						$session_id       = $linked->id;
						$mode             = LedgerMode::EXTERNAL;
						$prev['snapshot'] = Snapshot::take( $linked->id );
						$prev['session']  = array(
							'placement' => $linked->placement->value,
							'unit_id'   => $linked->unit_id,
							'course_id' => $linked->course_id,
						);
					}
				}
				$session = 0 === $session_id
					? $service->create( $input, $c->actor )
					: SessionService::converting( static fn() => $service->update( $session_id, $input, $c->actor ) );
				$c->ledger->put( 'live_lesson', $key, ImportObject::LIVE_SESSION, $session->id, $checksum, $mode, $prev, $c->run->id );
			}
		);
		Services::unit_repo()->forget( array( $unit_id ) );
	}

	private function zoom_groups(): array {
		$groups = $this->site->lessons();
		$types  = Reader::post_meta( array_map( static fn( Group $g ): int => $g->home, $groups ), array( 'type' ) );
		return array_values( array_filter( $groups, static fn( Group $g ): bool => in_array( Reader::str( $types[ $g->home ]['type'] ?? '' ), array( self::ZOOM_LESSON, self::STREAM_LESSON ), true ) ) );
	}

	private static function delete_sessions( array $ids ): void {
		$ids = Reader::ids( $ids );
		if ( array() === $ids ) {
			return;
		}
		Transaction::run(
			static function () use ( $ids ): void {
			Db::query( 'DELETE FROM %i WHERE session_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'live_occurrences' ) ), $ids ) );
				Db::query( 'DELETE FROM %i WHERE session_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'live_session_orgs' ) ), $ids ) );
				Db::query( 'DELETE FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'live_sessions' ) ), $ids ) );
			}
		);
		Services::strings()->delete_objects( TextObject::LIVE_SESSION, $ids );
		Services::live_session_repo()->forget();
	}

	private static function restore_sessions( array $sessions ): void {
		if ( array() === $sessions ) {
			return;
		}
		Transaction::run(
			static function () use ( $sessions ): void {
			foreach ( $sessions as $id => $was ) {
					$placement = Placement::tryFrom( (int) ( $was['placement'] ?? 0 ) ) ?? Placement::STANDALONE;
					$unit      = (int) ( $was['unit_id'] ?? 0 );
					$course    = (int) ( $was['course_id'] ?? 0 );
					Db::query(

							'UPDATE %i SET placement = %d, unit_id = NULLIF(%d, 0), course_id = NULLIF(%d, 0), updated_at = %s WHERE id = %d',
							Db::table( 'live_sessions' ),
							$placement->value,
							$unit,
							$course,
							Transaction::now(),
							(int) $id

					);
				}
			}
		);
		Services::live_session_repo()->forget();
	}

	private static function restore_units( array $units ): void {
		if ( array() === $units ) {
			return;
		}
		Transaction::run(
			static function () use ( $units ): void {
			foreach ( $units as $unit_id => $type ) {
					Db::query( 'UPDATE %i SET unit_type = %d, settings = NULL, updated_at = %s WHERE id = %d AND unit_type = %d', Db::table( 'units' ), $type, Transaction::now(), $unit_id, UnitType::LIVE->value );
				}
			}
		);
		Services::unit_repo()->forget( array_keys( $units ) );
	}
}

<?php

namespace RoosterLMS\Media;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Progress\CompletedBy;

defined( 'ABSPATH' ) || exit;

final class MediaProgressService {

	public const TOLERANCE = 1.1;

	public const SEC_PER_PAGE = 2;

	public const MAX_PAGES = 5000;

	public const MAX_BEAT_PAGES = 200;

	public function beat( int $user_id, int $item_id, array $beat, ?\DateTimeImmutable $now = null ): array {
		list( $item, $media, $cycle ) = $this->context( $user_id, $item_id );
		$now                          = $now ?? new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) );
		$at                           = $now->format( 'Y-m-d H:i:s' );
		$strict                       = MediaSettings::strict();
		$played                       = max( 0, (int) ( $beat['played_sec'] ?? 0 ) );
		$position                     = max( 0, (int) ( $beat['position_sec'] ?? 0 ) );
		$measure                      = $this->measure( $media );
		$shown                        = self::pages_of( $beat, $measure );
		$result                       = Transaction::run(
			static function () use ( $user_id, $item, $media, $cycle, $at, $now, $strict, $played, $position, $measure, $shown ): array {
			$row     = Db::row( 'SELECT * FROM %i WHERE user_id = %d AND item_id = %d AND cycle = %d FOR UPDATE', Db::table( 'media_progress' ), $user_id, $item->id, $cycle );
				$elapsed = null;
				if ( null !== $row && null !== $row['beat_at'] ) {
					$last    = new \DateTimeImmutable( (string) $row['beat_at'], new \DateTimeZone( 'UTC' ) );
					$elapsed = max( 0, $now->getTimestamp() - $last->getTimestamp() );
				}
				$allowed  = null === $elapsed ? 0 : (int) floor( $elapsed * self::TOLERANCE );
				$accepted = min( $played, $allowed );
				$seconds  = (int) ( $row['seconds_played'] ?? 0 ) + $accepted;
				$max      = (int) ( $row['max_percent'] ?? 0 );
				$map      = (string) ( $row['pages_map'] ?? '' );
				$seen     = (int) ( $row['pages_seen'] ?? 0 );
				if ( MediaKind::PDF === $media->kind ) {
					$room = null === $elapsed ? 1 : intdiv( $elapsed, self::SEC_PER_PAGE );
					foreach ( $shown as $page ) {
						if ( $room <= 0 ) {
							break;
						}
						if ( ! self::bit( $map, $page ) ) {
							$map = self::with_bit( $map, $page );
							++$seen;
							--$room;
						}
					}
					if ( null !== $measure ) {
						$max = max( $max, (int) floor( min( $seen, $measure ) * 100 / $measure ) );
					}
				} elseif ( null !== $measure ) {
					$max = max( $max, (int) floor( min( $seconds, $measure ) * 100 / $measure ) );
					if ( ! $strict ) {
						$max = max( $max, (int) floor( min( $position, $measure ) * 100 / $measure ) );
					}
				}
				$max      = min( 100, $max );
				$position = null !== $measure && MediaKind::PDF !== $media->kind ? min( $position, $measure ) : $position;
				Db::query(

						'INSERT INTO %i (user_id, item_id, cycle, media_id, position_sec, max_percent, seconds_played, pages_seen, pages_map, beat_at, updated_at) VALUES (%d, %d, %d, %d, %d, %d, %d, %d, UNHEX(%s), %s, %s) ON DUPLICATE KEY UPDATE media_id = VALUES(media_id), position_sec = VALUES(position_sec), max_percent = VALUES(max_percent), seconds_played = VALUES(seconds_played), pages_seen = VALUES(pages_seen), pages_map = VALUES(pages_map), beat_at = VALUES(beat_at), updated_at = VALUES(updated_at)',
						Db::table( 'media_progress' ),
						$user_id,
						$item->id,
						$cycle,
						$media->id,
						min( 4294967295, $position ),
						$max,
						min( 4294967295, $seconds ),
						min( 65535, $seen ),
						bin2hex( $map ),
						$at,
						$at

				);
				return array(
					'position_sec'   => $position,
					'max_percent'    => $max,
					'seconds_played' => $seconds,
					'pages_seen'     => $seen,
					'accepted_sec'   => $accepted,
				);
			}
		);
		$completed                    = false;
		if ( null !== $measure && $media->completes() && $result['max_percent'] >= (int) $media->required_percent ) {
			try {
				$completed = Services::progress()->complete_item( $user_id, $item->id, Actor::learner( $user_id ), CompletedBy::MEDIA, $at )->changed;
			} catch ( DomainError $e ) {
				$completed = false;
			}
		}
		return $result + array(
			'required_percent' => $media->required_percent,
			'length_known'     => null !== $measure,
			'completed'        => $completed,
		);
	}

	public function measure( Media $media ): ?int {
		if ( MediaKind::PDF === $media->kind ) {
			return null !== $media->pages && $media->pages > 0 ? $media->pages : null;
		}
		if ( null !== $media->duration_sec && $media->duration_sec > 0 ) {
			return $media->duration_sec;
		}
		if ( MediaOwner::UNIT !== $media->owner_type ) {
			return null;
		}
		$unit = Services::unit_repo()->lesson_fields( array( $media->owner_id ) )[ $media->owner_id ] ?? null;
		$sec  = (int) ( $unit?->duration_sec ?? 0 );
		return $sec > 0 ? $sec : null;
	}

	private static function pages_of( array $beat, ?int $measure ): array {
		$limit = min( self::MAX_PAGES, $measure ?? self::MAX_PAGES );
		$pages = array_merge( is_array( $beat['viewed'] ?? null ) ? array_values( $beat['viewed'] ) : array(), array( $beat['page'] ?? 0 ) );
		$out   = array();
		foreach ( array_slice( $pages, 0, self::MAX_BEAT_PAGES + 1 ) as $page ) {
			$page = (int) $page;
			if ( $page >= 1 && $page <= $limit ) {
				$out[ $page ] = $page;
			}
		}
		return array_values( $out );
	}

	private static function bit( string $map, int $page ): bool {
		$byte = intdiv( $page - 1, 8 );
		return $byte < strlen( $map ) && 0 !== ( ord( $map[ $byte ] ) & ( 1 << ( ( $page - 1 ) % 8 ) ) );
	}

	private static function with_bit( string $map, int $page ): string {
		$byte = intdiv( $page - 1, 8 );
		if ( strlen( $map ) <= $byte ) {
			$map = str_pad( $map, $byte + 1, "\0" );
		}
		$map[ $byte ] = chr( ord( $map[ $byte ] ) | ( 1 << ( ( $page - 1 ) % 8 ) ) );
		return $map;
	}

	public function get( int $user_id, int $item_id ): array {
		list( $item, $media, $cycle ) = $this->context( $user_id, $item_id );
		$row = Db::row( 'SELECT position_sec, max_percent, seconds_played, pages_seen FROM %i WHERE user_id = %d AND item_id = %d AND cycle = %d', Db::table( 'media_progress' ), $user_id, $item->id, $cycle );
		return array(
			'position_sec'     => (int) ( $row['position_sec'] ?? 0 ),
			'max_percent'      => (int) ( $row['max_percent'] ?? 0 ),
			'seconds_played'   => (int) ( $row['seconds_played'] ?? 0 ),
			'pages_seen'       => (int) ( $row['pages_seen'] ?? 0 ),
			'required_percent' => $media->required_percent,
			'length_known'     => null !== $this->measure( $media ),
		);
	}

	public static function max_percent( int $user_id, int $item_id, int $cycle ): int {
		return (int) Db::value( 'SELECT max_percent FROM %i WHERE user_id = %d AND item_id = %d AND cycle = %d', Db::table( 'media_progress' ), $user_id, $item_id, $cycle );
	}

	private function context( int $user_id, int $item_id ): array {
		$item = Services::curriculum_repo()->items( array( $item_id ) )[ $item_id ] ?? null;
		if ( $user_id <= 0 || null === $item ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		if ( ! Services::gate()->can_open_item( $user_id, $item_id )->allowed ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		$media = Services::media_repo()->for_owner( MediaOwner::UNIT, $item->unit_id, MediaRole::PRIMARY );
		if ( null === $media ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$enrolment = Services::enrolment_repo()->for_user( $user_id, array( $item->course_id ) )[ $item->course_id ] ?? null;
		return array( $item, $media, max( 1, (int) ( $enrolment?->cycle ?? 1 ) ) );
	}

	public static function trackable( Media $media ): bool {
		if ( MediaKind::PDF === $media->kind ) {
			return in_array( $media->source, array( MediaSource::FILE, MediaSource::EXTERNAL ), true );
		}
		return in_array( $media->source, array( MediaSource::FILE, MediaSource::EXTERNAL, MediaSource::YOUTUBE, MediaSource::VIMEO ), true );
	}

	public static function veto( $reason, $user_id = 0, $item_id = 0, $actor = null, $by = null ) {
		unset( $actor );
		if ( null !== $reason || CompletedBy::LEARNER !== $by || ! MediaSettings::block_manual() || ! MediaSettings::required_in_use() ) {
			return $reason;
		}
		$item = Services::curriculum_repo()->items( array( (int) $item_id ) )[ (int) $item_id ] ?? null;
		if ( null === $item ) {
			return $reason;
		}
		$media = Services::media_repo()->for_owner( MediaOwner::UNIT, $item->unit_id, MediaRole::PRIMARY );
		if ( null === $media || ! $media->completes() || ! self::trackable( $media ) || null === Services::media_progress()->measure( $media ) ) {
			return $reason;
		}
		$enrolment = Services::enrolment_repo()->for_user( (int) $user_id, array( $item->course_id ) )[ $item->course_id ] ?? null;
		$cycle     = max( 1, (int) ( $enrolment?->cycle ?? 1 ) );
		return self::max_percent( (int) $user_id, $item->id, $cycle ) >= (int) $media->required_percent ? null : 'media_required';
	}
}

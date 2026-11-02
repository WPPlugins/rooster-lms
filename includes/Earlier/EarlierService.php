<?php

namespace RoosterLMS\Earlier;

use RoosterLMS\Account\Announcement;
use RoosterLMS\Account\AnnouncementAudience;
use RoosterLMS\Account\AnnouncementRepository;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Core\Clock;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Authorize;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Jobs\CallbackHandler;
use RoosterLMS\Jobs\Run;
use RoosterLMS\Ledger\Event;
use RoosterLMS\Ledger\EventWriter;
use RoosterLMS\Ledger\Verb;
use RoosterLMS\Notify\NotificationKey;

defined( 'ABSPATH' ) || exit;

final class EarlierService {

	public const RUN_KIND = 'earlier';

	public const BATCH = 500;

	public const OPTION_KEYS = array( 'segment', 'send_at' );

	public static function authorize( Target $target, Actor $actor ): void {
		if ( $actor->is_trusted() ) {
			return;
		}
		Authorize::edit_post( $actor, $target->course->home_post_id );
	}

	public static function may_tell( int $course_id, int $user_id ): bool {
		$course = $course_id > 0 ? Services::course_repo()->get( $course_id ) : null;
		return null !== $course && $user_id > 0 && user_can( $user_id, 'edit_post', $course->home_post_id );
	}

	public static function preview( Target $target, Actor $actor, array $options = array() ): array {
		self::authorize( $target, $actor );
		$options  = self::options( $options );
		$courses  = Audience::courses( $target, $actor );
		$defaults = array();
		foreach ( EarlierMessages::languages() as $lang ) {
			$defaults[ $lang ] = EarlierMessages::defaults( $target, $lang );
		}
		return array(
			'count'      => Audience::count( $target, $courses, $options ),
			'course_ids' => $courses,
			'defaults'   => $defaults,
			'languages'  => EarlierMessages::languages(),
		);
	}

	public static function send( Target $target, $texts, Actor $actor, array $options = array() ): array {
		self::authorize( $target, $actor );
		$options = self::options( $options );
		$texts   = EarlierMessages::clean( $target, $texts );
		if ( '' !== (string) ( $options['send_at'] ?? '' ) ) {
			$scheduled = apply_filters( 'rooster_lms_earlier_learners_schedule', null, $target->course_id(), $target->unit_id, $texts, $options, $actor->user_id );
			if ( ! is_string( $scheduled ) || '' === $scheduled ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'send_at' ) );
			}
			return array(
				'announcement_id' => 0,
				'run_id'          => 0,
				'count'           => Audience::count( $target, Audience::courses( $target, $actor ), $options ),
				'scheduled'       => $scheduled,
			);
		}
		$courses = Audience::courses( $target, $actor );
		$count   = Audience::count( $target, $courses, $options );
		if ( $count <= 0 ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'audience' ) );
		}
		$lang = EarlierMessages::languages()[0];
		$text = $texts[ $lang ];
		$now = Clock::now();
		Db::query(

				'INSERT INTO %i (scope_type, scope_id, course_id, author_id, title, body, lang, status, notify, published_at, updated_at, audience, target_course_id) VALUES (%d, %d, %d, %d, %s, %s, %s, %d, 1, %s, %s, %d, %d)',
				Db::table( 'announcements' ),
				Announcement::SCOPE_COURSE,
				$target->course_id(),
				$target->unit_id,
				max( 0, $actor->user_id ),
				$text['subject'],
				$text['body'],
				$lang,
				Announcement::PUBLISHED,
				$now,
				$now,
				AnnouncementAudience::EARLIER_LEARNERS->value,
				$target->course_id()

		);
		$id = Db::insert_id();
		$a  = AnnouncementRepository::get( $id ) ?? DomainError::raise( ErrorCode::DB );
		EarlierMessages::store_translations( $a, $target, $texts );
		$run = Services::runs()->create(
			self::RUN_KIND,
			array(
				'announcement' => $id,
				'options'      => $options,
			),
			$actor
		);
		Services::runs()->enqueue( $run->id );
		do_action( 'rooster_lms_earlier_learners_sent', $id, $target->course_id(), $target->unit_id, $count, $actor->user_id );
		return array(
			'announcement_id' => $id,
			'run_id'          => $run->id,
			'count'           => $count,
			'scheduled'       => '',
		);
	}

	public static function handler(): CallbackHandler {
		return new CallbackHandler(
			self::RUN_KIND,
			static function ( Run $run, array $cursor, float $deadline ): ?array {
				unset( $deadline );
				$a = AnnouncementRepository::get( (int) ( $run->options['announcement'] ?? 0 ) );
				if ( null === $a || Announcement::PUBLISHED !== $a->status || AnnouncementAudience::EARLIER_LEARNERS->value !== $a->audience ) {
					return null;
				}
				try {
					$target = Target::of( $a->target_course_id, $a->course_id );
				} catch ( DomainError $e ) {
					unset( $e );
					return null;
				}
				$options = self::options( (array) ( $run->options['options'] ?? array() ) );
				$courses = Audience::courses( $target, $run->actor() );
				$people  = Audience::batch( $target, $courses, $options, (int) ( $cursor['after'] ?? 0 ), self::BATCH );
				$queued  = 0;
				foreach ( $people as $user_id ) {
					$queued += self::notify( $a, $target, $courses, $options, $user_id, $run->actor() ) ? 1 : 0;
				}
				Services::runs()->add_totals( $run->id, array( 'queued' => $queued ) );
				return count( $people ) < self::BATCH ? null : array( 'after' => (int) end( $people ) );
			}
		);
	}

	public static function notify( Announcement $a, Target $target, array $courses, array $options, int $user_id, Actor $actor ): bool {
		$done = (bool) Transaction::run(
			static function () use ( $a, $target, $courses, $options, $user_id, $actor ): bool {
				Services::people()->lock( $user_id );
				if ( ! Audience::includes( $target, $courses, $options, $user_id ) ) {
					return false;
				}
				( new EventWriter() )->record( new Event( Verb::OFFER_NOTICE_SENT, $actor, $user_id, $target->course_id(), $target->unit_id, 0, 0, null, $a->id ) );
				Services::notifier()->queue( NotificationKey::EARLIER_LEARNERS, $user_id, 0, array( 'announcement_ids' => array( $a->id ) ), $actor );
				return true;
			}
		);
		if ( $done ) {
			do_action( 'rooster_lms_earlier_learner_notified', $user_id, $a->id, $target->course_id(), $target->unit_id );
		}
		return $done;
	}

	public static function deliverable( int $user_id, array $payload ): ?array {
		if ( ! Services::consent()->may_send_offer( $user_id, Services::sales()->is_buyer( $user_id ) ) ) {
			return null;
		}
		$keep = array();
		foreach ( AnnouncementRepository::published( (array) ( $payload['announcement_ids'] ?? array() ) ) as $id => $a ) {
			if ( AnnouncementAudience::EARLIER_LEARNERS->value !== $a->audience ) {
				continue;
			}
			try {
				$target = Target::of( $a->target_course_id, $a->course_id );
			} catch ( DomainError $e ) {
				unset( $e );
				continue;
			}
			if ( ! Audience::holds( $target, $user_id ) ) {
				$keep[] = (int) $id;
			}
		}
		if ( array() === $keep ) {
			return null;
		}
		$payload['announcement_ids'] = $keep;
		return $payload;
	}

	public static function attended( int $user_id, array $courses ): array {
		$courses = array_values( array_filter( array_map( 'intval', $courses ), static fn( int $id ): bool => $id > 0 ) );
		if ( $user_id <= 0 || array() === $courses ) {
			return array();
		}
		return array_map( 'intval', Db::col( 'SELECT /* outside-tx */ DISTINCT course_id FROM %i WHERE user_id = %d AND course_id IN (' . implode( ',', array_fill( 0, count( $courses ), '%d' ) ) . ') ORDER BY course_id', array_merge( array( Db::table( 'enrolments' ), $user_id ), $courses ) ) );
	}

	public static function received( int $user_id ): array {
		if ( $user_id <= 0 ) {
			return array();
		}
		$out = array();
		foreach ( Db::rows( 'SELECT /* outside-tx */ occurred_at, course_id, item_id, ref_id FROM %i WHERE user_id = %d AND verb = %d ORDER BY occurred_at DESC, id DESC LIMIT 500', Db::table( 'events' ), $user_id, Verb::OFFER_NOTICE_SENT->value ) as $row ) {
			$out[] = array(
				'at'              => (string) $row['occurred_at'],
				'course_id'       => (int) $row['course_id'],
				'unit_id'         => (int) $row['item_id'],
				'announcement_id' => (int) $row['ref_id'],
			);
		}
		return $out;
	}

	public static function target_title( int $course_id, int $unit_id, string $lang = '' ): string {
		if ( $unit_id > 0 ) {
			return (string) ( Services::posts()->titles( ObjectType::UNIT, array( $unit_id ), $lang )[ $unit_id ]['title'] ?? '' );
		}
		return (string) ( Services::posts()->titles( ObjectType::COURSE, array( $course_id ), $lang )[ $course_id ]['title'] ?? '' );
	}

	public static function options( array $options ): array {
		$out     = array();
		$segment = $options['segment'] ?? array();
		if ( is_array( $segment ) && array() !== $segment ) {
			$clean = array();
			foreach ( $segment as $key => $value ) {
				if ( is_string( $key ) && 1 === preg_match( '/^[a-z_]{1,40}$/', $key ) && ( is_scalar( $value ) || null === $value ) ) {
					$clean[ $key ] = is_bool( $value ) || is_int( $value ) ? $value : sanitize_text_field( (string) $value );
				}
			}
			if ( array() !== $clean ) {
				ksort( $clean );
				$out['segment'] = $clean;
			}
		}
		$at = is_string( $options['send_at'] ?? null ) ? trim( str_replace( 'T', ' ', (string) $options['send_at'] ) ) : '';
		if ( 1 === preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}(:\d{2})?$/', $at ) ) {
			$out['send_at'] = strlen( $at ) === 16 ? $at . ':00' : $at;
		}
		return $out;
	}
}

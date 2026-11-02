<?php

namespace RoosterLMS\Messages;

use RoosterLMS\Core\Clock;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;

defined( 'ABSPATH' ) || exit;

final class MessageLog {

	public static function hash( string $email ): string {
		return hash( 'sha256', strtolower( trim( $email ) ) );
	}

	public static function claim( int $template_id, string $msg_key, int $user_id, string $email, LogObject $type, int $object_id, string $start ): int {
		$n = Db::query(

				'INSERT IGNORE INTO %i (template_id, msg_key, user_id, email_hash, object_type, object_id, occurrence_start, state, reason, lang, created_at) VALUES (%d, %s, %d, %s, %d, %d, %s, %d, %s, %s, %s)',
				Db::table( 'message_log' ),
				$template_id,
				$msg_key,
				$user_id,
				self::hash( $email ),
				$type->value,
				$object_id,
				$start,
				LogState::PREPARED->value,
				'',
				'',
				Clock::now()

		);
		return $n > 0 ? Db::insert_id() : 0;
	}

	public static function add( int $template_id, string $msg_key, int $user_id, string $email, LogObject $type, int $object_id, LogState $state, string $reason = '', string $lang = '' ): int {
		$now = Clock::now();
		Db::query(

				'INSERT INTO %i (template_id, msg_key, user_id, email_hash, object_type, object_id, occurrence_start, state, reason, lang, created_at, sent_at) VALUES (%d, %s, %d, %s, %d, %d, NULL, %d, %s, %s, %s, IF(%d = 1, %s, NULL))',
				Db::table( 'message_log' ),
				$template_id,
				$msg_key,
				$user_id,
				self::hash( $email ),
				$type->value,
				$object_id,
				$state->value,
				mb_substr( $reason, 0, 64 ),
				$lang,
				$now,
				LogState::SENT === $state ? 1 : 0,
				$now

		);
		return Db::insert_id();
	}

	public static function add_hashed( int $template_id, string $msg_key, LogObject $type, int $object_id, array $rows ): int {
		if ( array() === $rows ) {
			return 0;
		}
		global $wpdb;
		$now    = Clock::now();
		$values = array();
		foreach ( $rows as $row ) {
			$state    = $row[2];
			$values[] = SqlPart::of( '(%d, %s, %d, %s, %d, %d, NULL, %d, %s, %s, %s, ', $template_id, $msg_key, (int) $row[0], (string) $row[1], $type->value, $object_id, $state->value, mb_substr( (string) $row[3], 0, 64 ), (string) $row[4], $now )->add( LogState::SENT === $state ? SqlPart::of( '%s', $now ) : SqlPart::of( 'NULL' ) )->add( ')' );
		}
		return Db::query( SqlPart::of( 'INSERT INTO %i (template_id, msg_key, user_id, email_hash, object_type, object_id, occurrence_start, state, reason, lang, created_at, sent_at) VALUES ', Db::table( 'message_log' ) )->add( SqlPart::join( ', ', $values ) ) );
	}

	public static function mark_many( array $states ): int {
		if ( array() === $states ) {
			return 0;
		}
		global $wpdb;
		$case = SqlPart::of( '' );
		foreach ( $states as $id => $state ) {
			$case = $case->add( SqlPart::of( ' WHEN %d THEN %d', (int) $id, $state->value ) );
		}
		$ids = array_map( 'intval', array_keys( $states ) );
		return Db::query(
			SqlPart::of( 'UPDATE %i SET state = CASE id', Db::table( 'message_log' ) )->add( $case )->add( ' ELSE state END, sent_at = IF( ( CASE id' )->add( $case )->add( SqlPart::of( ' ELSE state END ) = %d, %s, sent_at )', LogState::SENT->value, Clock::now() ) )->add( SqlPart::of( ' WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', $ids ) )
		);
	}

	public static function mark( int $id, LogState $state, string $reason = '', string $lang = '' ): void {
		if ( $id <= 0 ) {
			return;
		}
		if ( LogState::SENT === $state ) {
			Db::query( 'UPDATE %i SET state = %d, reason = %s, lang = %s, sent_at = %s WHERE id = %d', Db::table( 'message_log' ), $state->value, mb_substr( $reason, 0, 64 ), $lang, Clock::now(), $id );
			return;
		}
		Db::query( 'UPDATE %i SET state = %d, reason = %s WHERE id = %d', Db::table( 'message_log' ), $state->value, mb_substr( $reason, 0, 64 ), $id );
	}

	public static function mark_queued( int $template_id, int $user_id, array $occurrences, LogState $state, string $lang = '' ): int {
		$occurrences = array_values( array_filter( array_map( 'intval', $occurrences ) ) );
		if ( $template_id <= 0 || array() === $occurrences ) {
			return 0;
		}
		global $wpdb;
		$sent = LogState::SENT === $state ? SqlPart::of( ', sent_at = %s, lang = %s', Clock::now(), $lang ) : SqlPart::of( '' );
		return Db::query(
			SqlPart::of( 'UPDATE %i SET state = %d', Db::table( 'message_log' ), $state->value )->add( $sent )->add( SqlPart::of(
				' WHERE template_id = %d AND user_id = %d AND object_type = %d AND state = %d',
				$template_id,
				$user_id,
				LogObject::OCCURRENCE->value,
				LogState::PREPARED->value
			) )->add( SqlPart::and_in( 'object_id', $occurrences ) )
		);
	}

	public static function notification( int $notification_id, \RoosterLMS\Notify\NotificationKey $key, int $user_id, array $row, \RoosterLMS\Notify\NotificationStatus $status, string $lang, string $email = '', int $tracked = 0 ): void {
		$state = match ( $status ) {
			\RoosterLMS\Notify\NotificationStatus::SENT => LogState::SENT,
			\RoosterLMS\Notify\NotificationStatus::FAILED => LogState::FAILED,
			default => LogState::SUPPRESSED,
		};
		if ( $tracked > 0 ) {
			self::mark( $tracked, $state, LogState::SENT === $state ? '' : $status->slug(), $lang );
		}
		$template = TemplateRepository::default_row( $key->value, $key->is_staff() ? Side::STAFF : Side::LEARNER );
		if ( in_array( $key, array( \RoosterLMS\Notify\NotificationKey::LIVE_REMINDER_24H, \RoosterLMS\Notify\NotificationKey::LIVE_REMINDER_1H ), true ) ) {
			$payload = json_decode( (string) ( $row['payload'] ?? '' ), true );
			$ids     = array();
			foreach ( (array) ( is_array( $payload ) ? ( $payload['live'] ?? array() ) : array() ) as $item ) {
				$ids[] = (int) ( is_array( $item ) ? ( $item['o'] ?? 0 ) : 0 );
			}
			self::mark_queued( null === $template ? 0 : $template->id, $user_id, $ids, $state, $lang );
			return;
		}
		if ( 0 === $tracked ) {
			self::add( null === $template ? 0 : $template->id, $key->value, $user_id, $email, LogObject::NOTIFICATION, $notification_id, $state, LogState::SENT === $state ? '' : $status->slug(), $lang );
		}
	}

	public static function prepare_notification( int $notification_id, \RoosterLMS\Notify\NotificationKey $key, int $user_id, string $email, string $lang ): int {
		if ( ! Tracking::on() ) {
			return 0;
		}
		$template = TemplateRepository::default_row( $key->value, $key->is_staff() ? Side::STAFF : Side::LEARNER );
		return self::add( null === $template ? 0 : $template->id, $key->value, $user_id, $email, LogObject::NOTIFICATION, $notification_id, LogState::PREPARED, '', $lang );
	}

	public static function invalidate( int $occurrence_id, string $keep = '' ): int {
		return Db::query(

				'UPDATE %i SET state = %d, reason = %s WHERE object_type = %d AND object_id = %d AND state = %d AND occurrence_start IS NOT NULL AND occurrence_start <> %s',
				Db::table( 'message_log' ),
				LogState::INVALIDATED->value,
				'' === $keep ? 'cancelled' : 'moved',
				LogObject::OCCURRENCE->value,
				$occurrence_id,
				LogState::PREPARED->value,
				'' === $keep ? '0000-00-00 00:00:00' : $keep

		);
	}

	public static function opened( int $id ): void {
		Db::query( 'UPDATE %i SET opened_at = COALESCE(opened_at, %s) WHERE id = %d', Db::table( 'message_log' ), Clock::now(), $id );
	}

	public static function clicked( int $id ): void {
		$now = Clock::now();
		Db::query( 'UPDATE %i SET clicked_at = COALESCE(clicked_at, %s), opened_at = COALESCE(opened_at, %s) WHERE id = %d', Db::table( 'message_log' ), $now, $now, $id );
	}

	public static function counts(): array {
		$out = array();
		foreach ( Db::rows( 'SELECT template_id, state, COUNT(*) AS n FROM %i GROUP BY template_id, state /* outside-tx */', Db::table( 'message_log' ) ) as $row ) {
			$out[ (int) $row['template_id'] ][ (int) $row['state'] ] = (int) $row['n'];
		}
		return $out;
	}

	public static function erase( int $user_id, string $email = '' ): int {
		$n = $user_id > 0 ? Db::query( 'DELETE FROM %i WHERE user_id = %d', Db::table( 'message_log' ), $user_id ) : 0;
		if ( '' !== $email ) {
			$n += Db::query( 'DELETE FROM %i WHERE email_hash = %s', Db::table( 'message_log' ), self::hash( $email ) );
		}
		return $n;
	}
}

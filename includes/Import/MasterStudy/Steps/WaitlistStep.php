<?php

namespace RoosterLMS\Import\MasterStudy\Steps;

use RoosterLMS\Community\CourseFacts;
use RoosterLMS\Core\Clock;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\I18n\Language;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\MasterStudy\Reader;
use RoosterLMS\Import\StepCount;

defined( 'ABSPATH' ) || exit;

final class WaitlistStep extends BaseStep {

	public const TYPE = 'waitlist';

	public const META = 'coming_soon_student_emails';

	public function key(): string {
		return 'waitlist';
	}

	public static function rows( int $after, int $limit ): array {
		global $wpdb;
		return Db::rows( 'SELECT meta_id, post_id, meta_value FROM %i WHERE meta_key = %s AND meta_id > %d ORDER BY meta_id LIMIT %d', $wpdb->postmeta, self::META, $after, max( 1, $limit ) );
	}

	public static function entries_of( string $raw ): array {
		$value = maybe_unserialize( $raw );
		$out   = array();
		foreach ( is_array( $value ) ? $value : array() as $item ) {
			$email = is_array( $item ) ? ( $item['email'] ?? '' ) : $item;
			$time  = is_array( $item ) ? ( $item['time'] ?? null ) : null;
			$email = is_string( $email ) ? strtolower( trim( $email ) ) : '';
			$at    = null;
			if ( $time instanceof \DateTimeInterface ) {
				$at = gmdate( 'Y-m-d H:i:s', $time->getTimestamp() );
			} elseif ( is_array( $time ) && isset( $time['date'] ) && is_string( $time['date'] ) ) {
				$ts = strtotime( $time['date'] . ' ' . (string) ( $time['timezone'] ?? 'UTC' ) );
				$at = false === $ts ? null : gmdate( 'Y-m-d H:i:s', $ts );
			} elseif ( is_numeric( $time ) && (int) $time > 0 ) {
				$at = gmdate( 'Y-m-d H:i:s', (int) $time );
			}
			$out[] = array(
				'email' => '' !== $email && is_email( $email ) && strlen( $email ) <= 190 ? $email : '',
				'at'    => $at,
			);
		}
		return $out;
	}

	public function count( ImportContext $c ): StepCount {
		unset( $c );
		$out   = array(
			'entries'   => 0,
			'courses'   => 0,
			'malformed' => 0,
		);
		$after = 0;
		do {
			$rows = self::rows( $after, 200 );
			if ( array() === $rows ) {
				break;
			}
			$after = (int) end( $rows )['meta_id'];
			foreach ( $rows as $row ) {
				$entries = self::entries_of( (string) $row['meta_value'] );
				if ( array() !== $entries ) {
					++$out['courses'];
				}
				foreach ( $entries as $e ) {
					'' === $e['email'] ? ++$out['malformed'] : ++$out['entries'];
				}
			}
		} while ( true );
		return new StepCount( $out['entries'] + $out['malformed'], $out );
	}

	public function batch( ImportContext $c, string $after, int $limit, float $deadline ): ?string {
		if ( $c->dry_run ) {
			return null;
		}
		$rows = self::rows( (int) $after, max( 1, min( 50, $limit ) ) );
		if ( array() === $rows ) {
			return null;
		}
		$posts   = array_map( static fn( array $r ): int => (int) $r['post_id'], $rows );
		$courses = $this->site->course_ids( $posts, false );
		$langs   = array();
		$want    = array_fill_keys( $posts, true );
		foreach ( $this->site->courses() as $group ) {
			foreach ( $group->members as $lang => $id ) {
				if ( isset( $want[ (int) $id ] ) ) {
					$langs[ (int) $id ] = Language::normalize( (string) $lang );
				}
			}
		}
		$launched = self::launched( array_values( array_filter( $courses ) ) );
		$sum      = array();
		$last     = null;
		foreach ( $rows as $row ) {
			if ( null !== $last && ! self::in_time( $deadline ) ) {
				break;
			}
			$last   = (int) $row['meta_id'];
			$post   = (int) $row['post_id'];
			$course = $courses[ $post ] ?? 0;
			$lang   = '' !== ( $langs[ $post ] ?? '' ) ? $langs[ $post ] : $this->site->default_lang();
			foreach ( self::entries_of( (string) $row['meta_value'] ) as $e ) {
				$slot         = $this->one( $c, $post, $course, $lang, $e, isset( $launched[ $course ] ) );
				$sum[ $slot ] = ( $sum[ $slot ] ?? 0 ) + 1;
				if ( isset( $launched[ $course ] ) && in_array( $slot, array( 'created', 'updated' ), true ) ) {
					$sum['launched'] = ( $sum['launched'] ?? 0 ) + 1;
				}
			}
		}
		$this->totals( $c, $sum );
		return null === $last ? null : (string) $last;
	}

	public static function launched( array $courses ): array {
		$courses = array_values( array_unique( array_filter( $courses ) ) );
		if ( array() === $courses ) {
			return array();
		}
		$out = array();
		foreach ( Db::rows( 'SELECT id, coming_soon_flags, available_from FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $courses ), '%d' ) ) . ')', array_merge( array( Db::table( 'courses' ) ), $courses ) ) as $r ) {
			$soon = ( (int) $r['coming_soon_flags'] & CourseFacts::COMING_SOON ) > 0;
			if ( ! $soon || ( null !== $r['available_from'] && (string) $r['available_from'] <= Clock::now() ) ) {
				$out[ (int) $r['id'] ] = true;
			}
		}
		return $out;
	}

	private function one( ImportContext $c, int $post, int $course, string $lang, array $e, bool $launched = false ): string {
		if ( '' === $e['email'] ) {
			return 'skipped_malformed';
		}
		if ( $course <= 0 ) {
			$this->finding( $c, 'waitlist_no_course', ImportObject::WAITLIST, $post );
			return 'skipped_no_course';
		}
		$key   = $post . ':' . md5( $e['email'] );
		$user  = get_user_by( 'email', $e['email'] );
		$uid   = $user instanceof \WP_User ? (int) $user->ID : 0;
		$check = self::checksum( array( $course, $uid, $e['email'], $e['at'], $lang, $launched ) );
		$own   = $this->entry( self::TYPE, $key );
		if ( null !== $own && $own->checksum === $check ) {
			return 'unchanged';
		}
		$at   = $e['at'] ?? Transaction::now();
		$told = $launched ? Transaction::now() : null;
		return (string) Transaction::run(
			static function () use ( $c, $key, $course, $uid, $e, $lang, $at, $check, $own, $told ): string {
				global $wpdb;
				$table = Db::table( 'course_waitlist' );
				$found = $uid > 0
					? Db::value( 'SELECT id FROM %i WHERE course_id = %d AND user_id = %d FOR UPDATE', $table, $course, $uid )
					: Db::value( 'SELECT id FROM %i WHERE course_id = %d AND email = %s FOR UPDATE', $table, $course, $e['email'] );
				if ( null !== $found && ( null === $own || (int) $found !== $own->object_id ) ) {
					return 'existing';
				}
				$notified = null === $told ? SqlPart::of( 'NULL' ) : SqlPart::of( '%s', $told );
				if ( null !== $found ) {
					Db::query( SqlPart::of( 'UPDATE %i SET lang = %s, confirmed_at = %s, created_at = %s', $table, $lang, $at, $at )->add( ( null === $told ? '' : SqlPart::of( ', notified_at = COALESCE( notified_at, ' )->add( $notified )->add( ' )' ) ) )->add( SqlPart::of( ' WHERE id = %d', (int) $found ) ) );
					$id = (int) $found;
				} elseif ( $uid > 0 ) {
					Db::query( SqlPart::of( 'INSERT INTO %i (course_id, user_id, email, lang, token, confirmed_at, created_at, notified_at) VALUES (%d, %d, NULL, %s, NULL, %s, %s, ', $table, $course, $uid, $lang, $at, $at )->add( $notified->add( ')' ) ) );
					$id = Db::insert_id();
				} else {
					Db::query( SqlPart::of( 'INSERT INTO %i (course_id, user_id, email, lang, token, confirmed_at, created_at, notified_at) VALUES (%d, NULL, %s, %s, %s, %s, %s, ', $table, $course, $e['email'], $lang, bin2hex( random_bytes( 16 ) ), $at, $at )->add( $notified->add( ')' ) ) );
					$id = Db::insert_id();
				}
				$c->ledger->put( self::TYPE, $key, ImportObject::WAITLIST, $id, $check, LedgerMode::COPIED, null, $c->run->id );
				return null === $found ? 'created' : 'updated';
			}
		);
	}

	public function undo( ImportContext $c, array $cursor, float $deadline ): ?array {
		return $this->walk(
			$c,
			ImportObject::WAITLIST,
			$cursor,
			$deadline,
			static function ( array $entries ): array {
			$ids = array_map( static fn( $e ): int => $e->object_id, $entries );
				Db::query( 'DELETE FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'course_waitlist' ) ), $ids ) );
				return $ids;
			}
		);
	}
}

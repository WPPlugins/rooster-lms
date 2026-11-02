<?php

namespace RoosterLMS\External;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;

defined( 'ABSPATH' ) || exit;

final class ExternalCourseRepository {

	public const COLUMNS = array( 'provider', 'ref', 'url', 'affiliate_url', 'button_label', 'price_minor', 'sale_price_minor', 'currency', 'rating_avg', 'rating_count', 'rating_dist', 'students', 'lectures', 'quizzes', 'content_sec', 'has_certificate', 'caption_langs', 'instructors_label', 'image_url', 'outline', 'source', 'account_id', 'feed_id', 'state', 'synced_at' );

	private array $memo = array();

	public function get( int $course_id ): ?ExternalCourse {
		if ( $course_id <= 0 ) {
			return null;
		}
		if ( ! array_key_exists( $course_id, $this->memo ) ) {
			$this->prime( array( $course_id ) );
		}
		$row = $this->memo[ $course_id ] ?? false;
		return false === $row ? null : $row;
	}

	public function prime( array $course_ids ): void {
		$ids = array_values( array_diff( array_unique( array_filter( array_map( 'intval', $course_ids ), static fn( int $id ): bool => $id > 0 ) ), array_keys( $this->memo ) ) );
		if ( array() === $ids ) {
			return;
		}
		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			foreach ( $chunk as $id ) {
				$this->memo[ $id ] = false;
			}
			$rows = Db::rows( 'SELECT * FROM %i WHERE course_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')', array_merge( array( Db::table( 'external_courses' ) ), $chunk ) );
			foreach ( $rows as $row ) {
				$this->memo[ (int) $row['course_id'] ] = ExternalCourse::from_row( $row );
			}
		}
	}

	public function upsert( int $course_id, array $values ): bool {
		$values = array_intersect_key( $values, array_flip( self::COLUMNS ) );
		$now    = Transaction::now();
		$new    = (bool) Transaction::run(
			static function () use ( $course_id, $values, $now ): bool {
				global $wpdb;
				$table  = Db::table( 'external_courses' );
				$exists = null !== Db::value( 'SELECT course_id FROM %i WHERE course_id = %d FOR UPDATE', $table, $course_id );
				if ( ! $exists ) {
					$values += array( 'url' => '' );
					$cols    = array( 'course_id', 'created_at', 'updated_at' );
					$vals    = array( SqlPart::of( '%d', $course_id ), SqlPart::of( '%s', $now ), SqlPart::of( '%s', $now ) );
					foreach ( $values as $column => $value ) {
						$cols[] = $column;
						$vals[] = self::literal( $value );
					}
					Db::query( SqlPart::of( 'INSERT INTO %i (', $table )->add( SqlPart::join( ', ', array_map( static fn( string $c ): SqlPart => SqlPart::of( '%i', $c ), $cols ) ) )->add( ') VALUES (' )->add( SqlPart::join( ', ', $vals ) )->add( ')' ) );
					return true;
				}
				$set = array( SqlPart::of( 'updated_at = %s', $now ) );
				foreach ( $values as $column => $value ) {
					$set[] = SqlPart::of( '%i = ', $column )->add( self::literal( $value ) );
				}
				Db::query( SqlPart::of( 'UPDATE %i SET ', $table )->add( SqlPart::join( ', ', $set ) )->add( SqlPart::of( ' WHERE course_id = %d', $course_id ) ) );
				return false;
			}
		);
		unset( $this->memo[ $course_id ] );
		return $new;
	}

	public function delete( int $course_id ): bool {
		$gone = Db::query( 'DELETE FROM %i WHERE course_id = %d', Db::table( 'external_courses' ), $course_id ) > 0;
		unset( $this->memo[ $course_id ] );
		return $gone;
	}

	public function count_click( int $course_id ): bool {
		$done = Db::query( 'UPDATE %i SET clicks = clicks + 1 WHERE course_id = %d AND state = %d', Db::table( 'external_courses' ), $course_id, ExternalState::LISTED->value ) > 0;
		unset( $this->memo[ $course_id ] );
		return $done;
	}

	public function page( int $page, int $per_page, ?ExternalProvider $provider = null, ?ExternalState $state = null, ?array $courses = null ): array {
		global $wpdb;
		if ( null !== $courses ) {
			$courses = array_values( array_unique( array_filter( array_map( 'intval', $courses ) ) ) );
			if ( array() === $courses ) {
				return array(
					'rows'  => array(),
					'total' => 0,
				);
			}
		}
		$where = array( '1 = 1' );
		if ( null !== $courses ) {
			$where[] = SqlPart::of( 'e.course_id IN (' . implode( ',', array_fill( 0, count( $courses ), '%d' ) ) . ')', $courses );
		}
		if ( null !== $provider ) {
			$where[] = SqlPart::of( 'e.provider = %d', $provider->value );
		}
		if ( null !== $state ) {
			$where[] = SqlPart::of( 'e.state = %d', $state->value );
		}
		$per_page = max( 1, min( 100, $per_page ) );
		$where    = SqlPart::join( ' AND ', $where );
		$total    = (int) Db::value( SqlPart::of( 'SELECT COUNT(*) FROM %i e WHERE ', Db::table( 'external_courses' ) )->add( $where ) );
		$rows     = Db::rows(
			SqlPart::of( 'SELECT e.course_id, e.provider, e.ref, e.state, e.clicks, e.source, e.synced_at, c.home_post_id, p.post_title FROM %i e JOIN %i c ON c.id = e.course_id LEFT JOIN %i p ON p.ID = c.home_post_id WHERE ', Db::table( 'external_courses' ), Db::table( 'courses' ), $wpdb->posts )->add( $where )->add( SqlPart::of( ' ORDER BY e.course_id DESC LIMIT %d OFFSET %d', $per_page, ( max( 1, $page ) - 1 ) * $per_page ) )
		);
		return array(
			'rows'  => $rows,
			'total' => $total,
		);
	}

	public function forget(): void {
		$this->memo = array();
	}

	private static function literal( $value ): SqlPart {
		global $wpdb;
		if ( null === $value ) {
			return SqlPart::of( 'NULL' );
		}
		if ( is_int( $value ) || is_bool( $value ) ) {
			return SqlPart::of( '%d', (int) $value );
		}
		if ( is_float( $value ) ) {
			return SqlPart::of( '%s', number_format( $value, 2, '.', '' ) );
		}
		return SqlPart::of( '%s', (string) $value );
	}
}

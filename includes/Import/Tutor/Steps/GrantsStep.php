<?php

namespace RoosterLMS\Import\Tutor\Steps;

use RoosterLMS\Content\ObjectType;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Services;
use RoosterLMS\Enrolment\EnrolmentStatus;
use RoosterLMS\Enrolment\GrantSource;
use RoosterLMS\Enrolment\ImportedGrant;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\Lms\LmsWrite;
use RoosterLMS\Import\Lms\RawReader;
use RoosterLMS\Import\Lms\TimeRules;
use RoosterLMS\Import\Tutor\Reader;
use RoosterLMS\Import\Tutor\Schema;
use RoosterLMS\Ledger\Event;
use RoosterLMS\Ledger\EventWriter;
use RoosterLMS\Ledger\Verb;

defined( 'ABSPATH' ) || exit;

final class GrantsStep extends TutorStep {

	public function key(): string {
		return 'grants';
	}

	protected function source_type(): string {
		return 'enrolment';
	}

	protected function object_type(): ImportObject {
		return ImportObject::GRANT;
	}

	protected function read( ImportContext $c, string $after, int $limit ): array {
		global $wpdb;
		$skip = array( 'auto-draft', 'inherit' );
		if ( ! RawReader::flag( $c->options['include_trash'] ?? false ) ) {
			$skip[] = 'trash';
		}
		$rows = Db::rows( 'SELECT ID, post_author, post_parent, post_status, post_date, post_date_gmt, post_modified, post_modified_gmt FROM %i WHERE post_type = %s AND post_status NOT IN (' . implode( ',', array_fill( 0, count( $skip ), '%s' ) ) . ') AND ID > %d ORDER BY ID LIMIT %d', array_merge( array( $wpdb->posts, Schema::ENROLLED ), $skip, array( self::after_id( $after ), max( 1, $limit ) ) ) );
		if ( array() === $rows ) {
			return array();
		}
		$users = array_values( array_unique( array_map( static fn( array $r ): int => (int) $r['post_author'], $rows ) ) );
		$all   = array();
		foreach ( array_chunk( RawReader::ids( $users ), RawReader::CHUNK ) as $chunk ) {
			foreach ( Db::rows( 'SELECT ID, post_author, post_parent, post_status, post_date, post_date_gmt, post_modified, post_modified_gmt FROM %i WHERE post_type = %s AND post_status NOT IN (' . implode( ',', array_fill( 0, count( $skip ), '%s' ) ) . ') AND post_author IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ') ORDER BY ID', array_merge( array( $wpdb->posts, Schema::ENROLLED ), $skip, $chunk ) ) as $row ) {
				$all[ (int) $row['ID'] ] = $row;
			}
		}
		foreach ( $rows as $row ) {
			$all[ (int) $row['ID'] ] = $row;
		}
		ksort( $all );
		$ids     = array_keys( $all );
		$meta    = RawReader::post_meta( $ids, array( Schema::M_ENROL_ORDER, Schema::M_ENROL_BUNDLE, Schema::M_ENROL_SUB ) );
		$keys    = array();
		$parents = array();
		foreach ( $all as $row ) {
			$keys[]    = Schema::U_EXPIRY . (int) $row['post_parent'];
			$parents[] = (int) $row['post_parent'];
		}
		$expiry    = RawReader::user_meta( $users, array_values( array_unique( $keys ) ) );
		$canonical = Reader::objects( ObjectType::COURSE, $parents );
		$group_of  = static fn( int $user, int $course_post ): string => $user . ':' . ( isset( $canonical[ $course_post ] ) ? 'c' . $canonical[ $course_post ] : 'p' . $course_post );
		$posts     = array();
		$groups    = array();
		foreach ( $all as $id => $row ) {
			$user         = (int) $row['post_author'];
			$parent       = (int) $row['post_parent'];
			$posts[ $id ] = array(
				'id'      => $id,
				'course'  => $parent,
				'status'  => sanitize_key( (string) $row['post_status'] ),
				'start'   => self::utc_or_local( $row['post_date_gmt'], $row['post_date'] ),
				'changed' => self::utc_or_local( $row['post_modified_gmt'], $row['post_modified'] ),
				'order'   => RawReader::int( $meta[ $id ][ Schema::M_ENROL_ORDER ] ?? 0 ),
				'bundle'  => RawReader::int( $meta[ $id ][ Schema::M_ENROL_BUNDLE ] ?? 0 ),
				'sub'     => RawReader::int( $meta[ $id ][ Schema::M_ENROL_SUB ] ?? 0 ),
				'expiry'  => TimeRules::from_local_unix( $expiry[ $user ][ Schema::U_EXPIRY . $parent ] ?? 0 ),
			);
			if ( null !== $posts[ $id ]['start'] ) {
				$groups[ $group_of( $user, $parent ) ][] = $id;
			}
		}
		$out = array();
		foreach ( $rows as $row ) {
			$id         = (int) $row['ID'];
			$user       = (int) $row['post_author'];
			$group      = $groups[ $group_of( $user, (int) $row['post_parent'] ) ] ?? array();
			$out[ $id ] = array_merge(
				$posts[ $id ],
				array(
					'user'  => $user,
					'group' => array_values( array_map( static fn( int $g ): array => $posts[ $g ], $group ) ),
				)
			);
		}
		return $out;
	}

	public static function merge( array $group ): array {
		$bits    = GrantSource::IMPORT->value;
		$start   = null;
		$expiry  = null;
		$newest  = null;
		$done    = false;
		$courses = array();
		foreach ( $group as $post ) {
			if ( (int) $post['order'] > 0 || (int) $post['bundle'] > 0 ) {
				$bits |= GrantSource::PURCHASE->value;
			}
			if ( (int) $post['sub'] > 0 ) {
				$bits |= GrantSource::SUBSCRIPTION->value;
			}
			$start  = null === $start ? (string) $post['start'] : min( $start, (string) $post['start'] );
			$expiry = null === $post['expiry'] ? $expiry : ( null === $expiry ? (string) $post['expiry'] : max( $expiry, (string) $post['expiry'] ) );
			if ( null === $newest || array( (string) $post['start'], (int) $post['id'] ) > array( (string) $newest['start'], (int) $newest['id'] ) ) {
				$newest = $post;
			}
			$done                             = $done || 'completed' === $post['status'];
			$courses[ (int) $post['course'] ] = true;
		}
		return array(
			'bits'   => $bits,
			'start'  => (string) $start,
			'status' => $done ? 'completed' : (string) ( $newest['status'] ?? '' ),
			'ended'  => (string) ( $newest['changed'] ?? $newest['start'] ?? $start ),
			'expiry' => $expiry,
			'posts'  => count( $courses ),
		);
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		unset( $entry );
		$user   = (int) $data['user'];
		$course = (int) ( Reader::objects( ObjectType::COURSE, array( (int) $data['course'] ) )[ (int) $data['course'] ] ?? 0 );
		if ( $course <= 0 ) {
			$this->finding( $c, 'enrolment_course_missing', ImportObject::POST, (int) $key, array( 'course' => (int) $data['course'] ) );
			return null;
		}
		if ( $user <= 0 || array() === RawReader::existing_users( array( $user ) ) ) {
			$this->finding( $c, 'deleted_user', ImportObject::GRANT, (int) $key );
			return null;
		}
		if ( null === $data['start'] || array() === (array) $data['group'] ) {
			$this->finding( $c, 'enrolment_without_date', ImportObject::GRANT, (int) $key );
			return null;
		}
		$merged = self::merge( (array) $data['group'] );
		if ( $merged['posts'] > 1 && (int) ( $data['group'][0]['id'] ?? 0 ) === (int) $key ) {
			$this->finding( $c, 'translation_conflict', ImportObject::GRANT, $user, array( 'course' => $course ) );
		}
		$status  = $merged['status'];
		$results = Services::grants()->import_grants( 0, $user, array( new ImportedGrant( $course, $merged['bits'], $merged['start'] ) ), $c->actor );
		$grant   = (int) ( $results[ $course ]->grant_id ?? 0 );
		if ( $grant <= 0 ) {
			$this->finding( $c, 'grant_not_created', ImportObject::GRANT, (int) $key );
			return null;
		}
		$ended = $merged['ended'];
		if ( in_array( $status, array( 'cancel', 'canceled', 'cancelled' ), true ) ) {
			$was = Db::row( 'SELECT sources, revoked_at FROM %i WHERE id = %d FOR UPDATE', Db::table( 'grants' ), $grant );
			Db::query( 'UPDATE %i SET sources = 0, revoked_at = %s, revoked_by = 0 WHERE id = %d', Db::table( 'grants' ), $ended, $grant );
			if ( null !== $was && null === $was['revoked_at'] ) {
				( new EventWriter() )->record( new Event( Verb::REVOKED, $c->actor, $user, $course, 0, 0, 0, (float) $was['sources'], $c->actor->ref_id, $ended ) );
			}
			Db::query( 'UPDATE %i SET status = %d, ended_at = %s WHERE user_id = %d AND course_id = %d', Db::table( 'enrolments' ), EnrolmentStatus::ENDED->value, $ended, $user, $course );
		} elseif ( 'pending' === $status ) {
			Db::query( 'UPDATE %i SET status = %d WHERE user_id = %d AND course_id = %d', Db::table( 'enrolments' ), EnrolmentStatus::PENDING->value, $user, $course );
		} elseif ( 'expired' === $status ) {
			$until = (string) ( $merged['expiry'] ?? $ended );
			Db::query( 'UPDATE %i SET status = %d, access_until = %s WHERE user_id = %d AND course_id = %d', Db::table( 'enrolments' ), EnrolmentStatus::EXPIRED->value, $until, $user, $course );
			Db::query( 'UPDATE %i SET expires_at = %s WHERE id = %d', Db::table( 'grants' ), $until, $grant );
		} elseif ( 'completed' === $status ) {
			Db::query( 'UPDATE %i SET status = %d WHERE user_id = %d AND course_id = %d AND status IN (%d, %d)', Db::table( 'enrolments' ), EnrolmentStatus::ACTIVE->value, $user, $course, EnrolmentStatus::PENDING->value, EnrolmentStatus::EXPIRED->value );
		} else {
			$this->finding( $c, 'enrolment_status_unknown', ImportObject::GRANT, $grant, array( 'status' => $status ) );
		}
		if ( null !== $merged['expiry'] && 'expired' !== $status ) {
			Db::query( 'UPDATE %i SET access_until = %s WHERE user_id = %d AND course_id = %d', Db::table( 'enrolments' ), (string) $merged['expiry'], $user, $course );
			Db::query( 'UPDATE %i SET expires_at = %s WHERE id = %d', Db::table( 'grants' ), (string) $merged['expiry'], $grant );
		}
		Services::grant_repo()->forget( $user );
		Services::enrolment_repo()->forget( $user );
		Services::gate()->forget();
		return new LmsWrite( ImportObject::GRANT, $grant );
	}
}

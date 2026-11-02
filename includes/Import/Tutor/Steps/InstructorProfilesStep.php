<?php

namespace RoosterLMS\Import\Tutor\Steps;

use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Services;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\Lms\LmsWrite;
use RoosterLMS\Import\Lms\RawReader;
use RoosterLMS\Import\MasterStudy\Steps\InstructorProfilesStep as MasterStudyProfiles;
use RoosterLMS\Import\Tutor\Reader;
use RoosterLMS\Import\Tutor\Schema;

defined( 'ABSPATH' ) || exit;

final class InstructorProfilesStep extends TutorStep {

	private const MAP = array(
		'first_name'               => 'first_name',
		'last_name'                => 'last_name',
		'description'              => 'description',
		Schema::U_BIO              => 'description',
		Schema::U_JOB_TITLE        => 'position',
		'_tutor_profile_facebook'  => 'facebook',
		'_tutor_profile_twitter'   => 'twitter',
		'_tutor_profile_linkedin'  => 'linkedin',
		'_tutor_profile_instagram' => 'instagram',
	);

	public function key(): string {
		return 'instructor_profiles';
	}

	protected function source_type(): string {
		return 'profile';
	}

	protected function object_type(): ImportObject {
		return ImportObject::PERSON;
	}

	public static function instructors( array $options ): array {
		global $wpdb;
		$out = array();
		foreach ( Db::rows( 'SELECT user_id, meta_value FROM %i WHERE meta_key = %s ORDER BY umeta_id', $wpdb->usermeta, Schema::U_INSTR_STATUS ) as $row ) {
			$out[ (int) $row['user_id'] ] = sanitize_key( (string) $row['meta_value'] );
		}
		$courses = Reader::course_posts( $options );
		foreach ( array_chunk( $courses, RawReader::CHUNK ) as $chunk ) {
			foreach ( Db::col( 'SELECT DISTINCT post_author FROM %i WHERE post_author > 0 AND ID IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')', array_merge( array( $wpdb->posts ), $chunk ) ) as $user ) {
				$out[ (int) $user ] ??= '';
			}
			foreach ( Db::col( 'SELECT DISTINCT user_id FROM %i WHERE meta_key = %s AND meta_value IN (' . implode( ',', array_fill( 0, count( $chunk ), '%s' ) ) . ')', array_merge( array( $wpdb->usermeta, Schema::U_INSTR_COURSE ), array_map( 'strval', $chunk ) ) ) as $user ) {
				$out[ (int) $user ] ??= '';
			}
		}
		$exists = RawReader::existing_users( array_keys( $out ) );
		$out    = array_intersect_key( $out, $exists );
		ksort( $out );
		return $out;
	}

	protected function read( ImportContext $c, string $after, int $limit ): array {
		$users = array();
		foreach ( self::instructors( $c->options ) as $user => $status ) {
			if ( $user > self::after_id( $after ) ) {
				$users[ $user ] = $status;
			}
			if ( count( $users ) >= $limit ) {
				break;
			}
		}
		if ( array() === $users ) {
			return array();
		}
		$meta = RawReader::user_meta( array_keys( $users ), array_merge( array_keys( self::MAP ), array( Schema::U_PHOTO, Schema::U_WEBSITE ) ) );
		$out  = array();
		foreach ( $users as $user => $status ) {
			$m      = array();
			$source = $meta[ $user ] ?? array();
			foreach ( self::MAP as $from => $to ) {
				$value = RawReader::str( $source[ $from ] ?? '' );
				if ( '' !== $value ) {
					$m[ $to ] = $value;
				}
			}
			$photo = RawReader::int( $source[ Schema::U_PHOTO ] ?? 0 );
			if ( $photo > 0 ) {
				$m['stm_lms_user_avatar'] = (string) wp_get_attachment_url( $photo );
			}
			$out[ $user ] = array(
				'status' => $status,
				'meta'   => $m,
			);
		}
		return $out;
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		$user   = (int) $key;
		$status = (string) $data['status'];
		if ( '' !== $status && 'approved' !== $status ) {
			$this->finding( $c, 'instructor_not_approved', ImportObject::PERSON, $user, array( 'status' => $status ) );
			return null;
		}
		if ( null === $entry && isset( Services::person_repo()->for_users( array( $user ) )[ $user ] ) ) {
			$this->finding( $c, 'profile_exists', ImportObject::PERSON, $user );
			return null;
		}
		$profile = MasterStudyProfiles::profile( $user, (array) $data['meta'], true );
		if ( null === $entry || null === Services::person_repo()->get( $entry->object_id ) ) {
			$person = Services::persons()->create( $profile['data'], $c->actor );
		} else {
			$patch = $profile['data'];
			unset( $patch['user_id'], $patch['state'] );
			$person = Services::persons()->update( $entry->object_id, $patch, $c->actor );
		}
		foreach ( $profile['findings'] as $finding ) {
			$this->finding( $c, $finding, ImportObject::PERSON, $person->id, array( 'user' => $user ) );
		}
		return new LmsWrite( ImportObject::PERSON, $person->id );
	}

	protected function alive( ImportContext $c, LedgerEntry $entry ): bool {
		return null !== Services::person_repo()->get( $entry->object_id );
	}

	protected function unwrite( ImportContext $c, array $entries ): array {
		foreach ( self::object_ids( $entries ) as $id ) {
			if ( null !== Services::person_repo()->get( $id ) ) {
				Services::persons()->delete( $id, $c->actor );
			}
		}
		return self::object_ids( $entries );
	}
}

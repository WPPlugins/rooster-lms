<?php

namespace RoosterLMS\Import\LearnDash\Steps;

use RoosterLMS\Content\CompletionRule;
use RoosterLMS\Content\CourseSettings;
use RoosterLMS\Content\CourseVisibility;
use RoosterLMS\Content\EnrolPolicy;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Content\StaffRole;
use RoosterLMS\Content\Taxonomies;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LearnDash\LdSite;
use RoosterLMS\Import\LearnDash\LdStep;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\Lms\LmsWrite;
use RoosterLMS\Import\Lms\RawReader;
use RoosterLMS\Import\Lms\Undo;

defined( 'ABSPATH' ) || exit;

final class CoursesStep extends LdStep {

	private const META = array( 'ir_shared_instructor_ids', '_learndash_course_grid_duration', '_ld_certificate' );

	public function key(): string {
		return 'courses';
	}

	protected function source_type(): string {
		return 'course';
	}

	protected function object_type(): ImportObject {
		return ImportObject::COURSE;
	}

	public static function taxonomies(): array {
		return array( CategoriesStep::TAXONOMY, Taxonomies::COURSE_CATEGORY, TagsStep::COURSE_TAG, Taxonomies::COURSE_TAG );
	}

	protected function read( ImportContext $c, string $after, int $limit ): array {
		$groups = array();
		foreach ( $this->site( $c )->course_groups( $c->options ) as $group ) {
			if ( $group->home > self::after_id( $after ) ) {
				$groups[ $group->home ] = $group;
			}
			if ( count( $groups ) >= $limit ) {
				break;
			}
		}
		$ids = array();
		foreach ( $groups as $group ) {
			$ids = array_merge( $ids, $group->ids() );
		}
		$settings = $this->site( $c )->course_settings( $ids );
		$meta     = RawReader::post_meta( $ids, self::META );
		$posts    = LdSite::posts( $ids );
		$out      = array();
		foreach ( $groups as $home => $group ) {
			$s     = $settings[ $home ] ?? array();
			$texts = array();
			foreach ( $group->members as $lang => $id ) {
				$texts[ $lang ] = sha1( ( $posts[ $id ]['title'] ?? '' ) . "\0" . ( $posts[ $id ]['status'] ?? '' ) );
			}
			$shared       = $meta[ $home ]['ir_shared_instructor_ids'] ?? '';
			$out[ $home ] = array(
				'members'   => $group->members,
				'texts'     => $texts,
				'author'    => (int) ( $posts[ $home ]['author'] ?? 0 ),
				'shared'    => RawReader::ids( is_array( $shared ) ? $shared : explode( ',', RawReader::str( $shared ) ) ),
				'price'     => LdSite::price_type( $s ),
				'button'    => RawReader::str( $s['custom_button_url'] ?? '' ),
				'expire'    => LdSite::on( $s['expire_access'] ?? '' ) ? RawReader::int( $s['expire_access_days'] ?? 0 ) : 0,
				'linear'    => ! LdSite::on( $s['course_disable_lesson_progression'] ?? '' ),
				'start'     => LdSite::date( $s['course_start_date'] ?? '' ),
				'end'       => LdSite::date( $s['course_end_date'] ?? '' ),
				'seats'     => RawReader::int( $s['course_seats_limit'] ?? 0 ),
				'duration'  => RawReader::int( $meta[ $home ]['_learndash_course_grid_duration'] ?? 0 ),
				'points_in' => (float) RawReader::str( $s['course_points_access'] ?? '' ),
				'exam'      => RawReader::int( $s['exam_challenge'] ?? 0 ),
			);
		}
		return $out;
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		self::tree_locks( true, false );
		$members = array_map( 'intval', (array) $data['members'] );
		$this->adopt_posts( $c, array_values( $members ), PostTypes::COURSE, self::taxonomies() );
		$course = null !== $entry && null !== Services::course_repo()->get( $entry->object_id ) ? $entry->object_id : Services::courses()->register_group( ObjectType::COURSE, $members, (int) $key, $c->actor );
		Services::course_repo()->forget( array( $course ), array_values( $members ) );
		$policy = match ( (string) $data['price'] ) {
			'open', 'free' => EnrolPolicy::OPEN,
			'paynow', 'subscribe' => EnrolPolicy::PURCHASE,
			default => EnrolPolicy::GRANTED,
		};
		Services::courses()->update_settings( $course, new CourseSettings( CourseVisibility::PUBLIC, $policy, CompletionRule::ALL_REQUIRED, 100, (bool) $data['linear'] ), $c->actor );
		global $wpdb;
		$duration = (int) $data['duration'];
		$label    = $duration > 0 ? sprintf( '%d:%02d', intdiv( $duration, 3600 ), intdiv( $duration % 3600, 60 ) ) : '';
		Db::query(
			SqlPart::of( 'UPDATE %i SET access_days = NULLIF(%d, 0), capacity = %d, duration_label = %s', Db::table( 'courses' ), min( 65535, (int) $data['expire'] ), min( 4294967295, (int) $data['seats'] ), $label )->add( null === $data['start'] ? SqlPart::of( ', available_from = NULL' ) : SqlPart::of( ', available_from = %s', $data['start'] ) )->add( null === $data['end'] ? SqlPart::of( ', available_until = NULL' ) : SqlPart::of( ', available_until = %s', $data['end'] ) )->add( SqlPart::of( ' WHERE id = %d', $course ) )
		);
		$this->staff( $course, (int) $data['author'], (array) $data['shared'] );
		Services::course_repo()->forget( array( $course ) );
		$this->site( $c )->forget_courses();
		if ( 'closed' === $data['price'] && '' !== $data['button'] ) {
			$this->finding( $c, 'closed_button_url', ImportObject::COURSE, $course );
		}
		if ( 'subscribe' === $data['price'] ) {
			$this->finding( $c, 'subscription_price', ImportObject::COURSE, $course );
		}
		if ( $data['points_in'] > 0 ) {
			$this->finding( $c, 'points_to_enrol', ImportObject::COURSE, $course );
		}
		if ( (int) $data['exam'] > 0 ) {
			$this->finding( $c, 'exam_challenge', ImportObject::COURSE, $course );
		}
		return new LmsWrite( ImportObject::COURSE, $course );
	}

	private function staff( int $course, int $author, array $shared ): void {
		global $wpdb;
		$ids    = array_values( array_unique( array_filter( array_merge( array( $author ), array_map( 'intval', $shared ) ) ) ) );
		$exists = RawReader::existing_users( $ids );
		$staff  = array();
		foreach ( $ids as $id ) {
			if ( isset( $exists[ $id ] ) && ! user_can( $id, 'manage_options' ) ) {
				$staff[] = $id;
			}
		}
		Db::query( 'DELETE FROM %i WHERE course_id = %d AND role IN (%d, %d)', Db::table( 'course_staff' ), $course, StaffRole::PRINCIPAL->value, StaffRole::INSTRUCTOR->value );
		$values = array();
		foreach ( $staff as $index => $user ) {
			$values[] = SqlPart::of( '(%d, %d, %d, %d)', $course, $user, ( 0 === $index ? StaffRole::PRINCIPAL : StaffRole::INSTRUCTOR )->value, $index + 1 );
		}
		if ( array() !== $values ) {
			Db::query( SqlPart::of( 'INSERT INTO %i (course_id, user_id, role, position) VALUES ', Db::table( 'course_staff' ) )->add( SqlPart::join( ', ', $values ) )->add( ' ON DUPLICATE KEY UPDATE role = VALUES(role), position = VALUES(position)' ) );
		}
		\RoosterLMS\Content\CourseStaffService::invalidate_staff_users();
		Services::course_staff()->repair( array( $course ) );
	}

	protected function alive( ImportContext $c, LedgerEntry $entry ): bool {
		return null !== Services::course_repo()->get( $entry->object_id );
	}

	protected function undo_phases( ImportContext $c ): array {
		return array(
			fn( array $cur, float $deadline ): ?array => $this->walk( $c, ImportObject::COURSE, 'course', $cur, $deadline, static fn( array $entries ): array => Undo::delete_courses( array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries ) ), 20 ),
			$this->restore_phase( $c, array( PostTypes::COURSE ) ),
		);
	}
}

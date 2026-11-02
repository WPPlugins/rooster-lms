<?php

namespace RoosterLMS\Import\Tutor\Steps;

use RoosterLMS\Content\CompletionRule;
use RoosterLMS\Content\CourseStaffService;
use RoosterLMS\Content\CourseVisibility;
use RoosterLMS\Content\EnrolPolicy;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Content\StaffRole;
use RoosterLMS\Content\Taxonomies;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\Lms\LmsWrite;
use RoosterLMS\Import\Lms\RawReader;
use RoosterLMS\Import\Lms\Undo;
use RoosterLMS\Import\Tutor\Reader;
use RoosterLMS\Import\Tutor\Schema;

defined( 'ABSPATH' ) || exit;

final class CoursesStep extends TutorStep {

	private const META = array( Schema::M_SETTINGS, Schema::M_PUBLIC, Schema::M_SELLING, Schema::M_PRICE_TYPE, Schema::M_PRICE, Schema::M_PRODUCT, Schema::M_DURATION, Schema::M_LEVEL, Schema::M_ENABLE_QA );

	public const TAXONOMIES = array( Schema::CATEGORY, Schema::TAG, Taxonomies::COURSE_CATEGORY, Taxonomies::COURSE_TAG );

	public function key(): string {
		return 'courses';
	}

	protected function source_type(): string {
		return 'course';
	}

	protected function object_type(): ImportObject {
		return ImportObject::COURSE;
	}

	protected function read( ImportContext $c, string $after, int $limit ): array {
		global $wpdb;
		$groups = array();
		foreach ( Reader::course_groups( $c->options ) as $group ) {
			if ( $group->home > self::after_id( $after ) ) {
				$groups[ $group->home ] = $group;
			}
			if ( count( $groups ) >= $limit ) {
				break;
			}
		}
		if ( array() === $groups ) {
			return array();
		}
		$ids = array();
		foreach ( $groups as $group ) {
			$ids = array_merge( $ids, $group->ids() );
		}
		$meta  = RawReader::post_meta( array_keys( $groups ), self::META );
		$posts = array();
		foreach ( Db::rows( 'SELECT ID, post_author, post_status FROM %i WHERE ID IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( $wpdb->posts ), $ids ) ) as $row ) {
			$posts[ (int) $row['ID'] ] = $row;
		}
		$staff = array();
		foreach ( Db::rows( 'SELECT user_id, meta_value FROM %i WHERE meta_key = %s AND meta_value IN (' . implode( ',', array_fill( 0, count( $ids ), '%s' ) ) . ') ORDER BY umeta_id', array_merge( array( $wpdb->usermeta, Schema::U_INSTR_COURSE ), array_map( 'strval', $ids ) ) ) as $row ) {
			$staff[ (int) $row['meta_value'] ][] = (int) $row['user_id'];
		}
		$expiry_on = RawReader::flag( Reader::option( 'enrollment_expiry_enabled' ) );
		$monetize  = RawReader::str( Reader::option( 'monetize_by' ) );
		$out       = array();
		foreach ( $groups as $home => $group ) {
			$m        = $meta[ $home ] ?? array();
			$settings = is_array( $m[ Schema::M_SETTINGS ] ?? null ) ? $m[ Schema::M_SETTINGS ] : array();
			$teachers = array( (int) ( $posts[ $home ]['post_author'] ?? 0 ) );
			foreach ( array_merge( array( $home ), $group->ids() ) as $id ) {
				$teachers = array_merge( $teachers, $staff[ $id ] ?? array() );
			}
			$duration     = is_array( $m[ Schema::M_DURATION ] ?? null ) ? $m[ Schema::M_DURATION ] : array();
			$drip         = RawReader::flag( $settings['enable_content_drip'] ?? false ) ? RawReader::str( $settings['content_drip_type'] ?? '' ) : '';
			$out[ $home ] = array(
				'members'  => $group->members,
				'teachers' => array_values( array_unique( array_filter( $teachers ) ) ),
				'policy'   => self::policy( $m, $monetize )->value,
				'price'    => RawReader::str( $m[ Schema::M_PRICE ] ?? '' ),
				'capacity' => RawReader::int( $settings['maximum_students'] ?? 0 ),
				'days'     => $expiry_on ? RawReader::int( $settings['enrollment_expiry'] ?? 0 ) : 0,
				'days_off' => ! $expiry_on && RawReader::int( $settings['enrollment_expiry'] ?? 0 ) > 0,
				'sequence' => 'unlock_sequentially' === $drip,
				'level'    => LevelsStep::slug_of( $m[ Schema::M_LEVEL ] ?? '' ),
				'hours'    => RawReader::int( $duration['hours'] ?? 0 ),
				'minutes'  => RawReader::int( $duration['minutes'] ?? 0 ),
				'qa'       => sanitize_key( RawReader::str( $m[ Schema::M_ENABLE_QA ] ?? '' ) ),
				'retake'   => RawReader::flag( $settings['enable_course_retake'] ?? false ),
				'period'   => RawReader::flag( $settings['course_enrollment_period'] ?? false ) || RawReader::flag( $settings['pause_enrollment'] ?? false ),
			);
		}
		return $out;
	}

	public static function policy( array $m, string $monetize ): EnrolPolicy {
		if ( 'yes' === strtolower( RawReader::str( $m[ Schema::M_PUBLIC ] ?? '' ) ) ) {
			return EnrolPolicy::OPEN;
		}
		$paid = 'paid' === strtolower( RawReader::str( $m[ Schema::M_PRICE_TYPE ] ?? '' ) );
		$sell = strtolower( RawReader::str( $m[ Schema::M_SELLING ] ?? '' ) );
		if ( '' !== $sell && 'free' !== $sell ) {
			$paid = true;
		}
		if ( in_array( $monetize, array( 'wc', 'edd' ), true ) && RawReader::int( $m[ Schema::M_PRODUCT ] ?? 0 ) > 0 && 'free' !== strtolower( RawReader::str( $m[ Schema::M_PRICE_TYPE ] ?? '' ) ) ) {
			$paid = true;
		}
		return $paid ? EnrolPolicy::PURCHASE : EnrolPolicy::OPEN;
	}

	public static function duration_label( int $hours, int $minutes ): string {
		if ( $hours > 0 && $minutes > 0 ) {
			/* translators: 1: hours, 2: minutes (a course's length imported from Tutor LMS). */
			return sprintf( __( '%1$d h %2$d min', 'rooster-lms' ), $hours, $minutes );
		}
		if ( $hours > 0 ) {
			/* translators: %d: hours (a course's length imported from Tutor LMS). */
			return sprintf( __( '%d h', 'rooster-lms' ), $hours );
		}
		/* translators: %d: minutes (a course's length imported from Tutor LMS). */
		return $minutes > 0 ? sprintf( __( '%d min', 'rooster-lms' ), $minutes ) : '';
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		$home    = (int) $key;
		$members = (array) $data['members'];
		$this->adopt_posts( $c, array_values( $members ), PostTypes::COURSE, self::TAXONOMIES );
		$course = null !== $entry && null !== Services::course_repo()->get( $entry->object_id )
			? $entry->object_id
			: Services::courses()->register_group( ObjectType::COURSE, $members, $home, $c->actor );
		Services::course_repo()->forget( array( $course ), array_values( $members ) );
		$policy = EnrolPolicy::from( (int) $data['policy'] );
		Db::query( 'UPDATE %i SET visibility = %d, enrol_policy = %d, completion_rule = %d, completion_percent = 100, sequential = %d WHERE id = %d', Db::table( 'courses' ), CourseVisibility::PUBLIC->value, $policy->value, CompletionRule::ALL_REQUIRED->value, $data['sequence'] ? 1 : 0, $course );
		Services::gate()->forget();
		$level = '' !== $data['level'] ? Services::course_levels()->by_slug( (string) $data['level'] ) : null;
		if ( '' !== $data['level'] && null === $level ) {
			$this->finding( $c, 'level_unmapped', ImportObject::COURSE, $course );
		}
		$label = self::duration_label( (int) $data['hours'], (int) $data['minutes'] );
		$qa    = match ( (string) $data['qa'] ) {
			'yes' => 2,
			'no' => 1,
			default => 0,
		};
		$days = min( 65535, (int) $data['days'] );
		Db::query(

				'UPDATE %i SET level_id = NULLIF(%d, 0), capacity = %d, access_days = NULLIF(%d, 0), duration_label = %s, qa_mode = %d WHERE id = %d',
				Db::table( 'courses' ),
				null === $level ? 0 : $level->id,
				(int) $data['capacity'],
				$days,
				$label,
				$qa,
				$course

		);
		if ( '' !== $label ) {
			Services::strings()->register( TextObject::COURSE, $course, $label, 'duration_label' );
		}
		$this->staff( $course, (array) $data['teachers'] );
		Services::course_repo()->forget( array( $course ) );
		foreach ( array(
			'days_off' => 'access_days_not_applied',
			'retake'   => 'course_retake_setting',
			'period'   => 'enrolment_period_setting',
		) as $flag => $check ) {
			if ( ! empty( $data[ $flag ] ) ) {
				$this->finding( $c, $check, ImportObject::COURSE, $course );
			}
		}
		if ( EnrolPolicy::PURCHASE === $policy && '' !== (string) $data['price'] ) {
			$this->finding( $c, 'course_price_native', ImportObject::COURSE, $course );
		}
		return new LmsWrite( ImportObject::COURSE, $course );
	}

	private function staff( int $course, array $teachers ): void {
		global $wpdb;
		$exists = RawReader::existing_users( $teachers );
		$staff  = array_values( array_filter( $teachers, static fn( int $id ): bool => isset( $exists[ $id ] ) ) );
		Db::query( 'DELETE FROM %i WHERE course_id = %d AND role IN (%d, %d)', Db::table( 'course_staff' ), $course, StaffRole::PRINCIPAL->value, StaffRole::INSTRUCTOR->value );
		$values = array();
		foreach ( $staff as $index => $user_id ) {
			$values[] = SqlPart::of( '(%d, %d, %d, %d)', $course, $user_id, ( 0 === $index ? StaffRole::PRINCIPAL : StaffRole::INSTRUCTOR )->value, $index + 1 );
		}
		if ( array() !== $values ) {
			Db::query( SqlPart::of( 'INSERT INTO %i (course_id, user_id, role, position) VALUES ', Db::table( 'course_staff' ) )->add( SqlPart::join( ', ', $values ) )->add( ' ON DUPLICATE KEY UPDATE role = VALUES(role), position = VALUES(position)' ) );
		}
		CourseStaffService::invalidate_staff_users();
		Services::course_staff()->repair( array( $course ) );
	}

	protected function alive( ImportContext $c, LedgerEntry $entry ): bool {
		return null !== Services::course_repo()->get( $entry->object_id );
	}

	public function finalise( ImportContext $c, array $cursor, float $deadline ): ?array {
		global $wpdb;
		if ( $c->dry_run ) {
			return null;
		}
		$after = (string) ( $cursor['after'] ?? '' );
		foreach ( Reader::course_groups( $c->options ) as $group ) {
			if ( '' !== $after && $group->home <= (int) $after ) {
				continue;
			}
			$course = (int) ( Reader::ledger( 'course', array( (string) $group->home ) )[ (string) $group->home ] ?? 0 );
			if ( $course > 0 ) {
				$ids  = $group->ids();
				$cats = array_map(
					'intval',
					Db::col(

							'SELECT DISTINCT ct.category_id FROM %i tr JOIN %i tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = %s JOIN %i ct ON ct.term_id = tt.term_id JOIN %i cat ON cat.id = ct.category_id AND cat.state = 1 WHERE tr.object_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') ORDER BY ct.category_id',
							array_merge( array( $wpdb->term_relationships, $wpdb->term_taxonomy, Taxonomies::COURSE_CATEGORY, Db::table( 'category_terms' ), Db::table( 'categories' ) ), $ids )

					)
				);
				if ( array() !== $cats ) {
					try {
						Services::categories()->set_filing( ObjectType::COURSE, $course, $cats, $c->actor );
					} catch ( \RoosterLMS\Domain\DomainError $e ) {
						$this->finding( $c, 'filing_failed', ImportObject::COURSE, $course, array( 'code' => $e->error->value ) );
					}
				}
			}
			$after = (string) $group->home;
			if ( ! self::in_time( $deadline ) ) {
				return array( 'after' => $after );
			}
		}
		return null;
	}

	protected function undo_plan(): array {
		return array(
			array(
				'course',
				static function ( ImportContext $c, array $entries ): void {
					unset( $c );
					Undo::delete_courses( self::object_ids( $entries ) );
				},
			),
			$this->restore_phase( PostTypes::COURSE ),
		);
	}
}

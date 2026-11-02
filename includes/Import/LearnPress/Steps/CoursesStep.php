<?php

namespace RoosterLMS\Import\LearnPress\Steps;

use RoosterLMS\Categories\CategoryTaxonomy;
use RoosterLMS\Content\CompletionRule;
use RoosterLMS\Content\CourseSettings;
use RoosterLMS\Content\CourseStaffService;
use RoosterLMS\Content\CourseVisibility;
use RoosterLMS\Content\EnrolPolicy;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Content\StaffRole;
use RoosterLMS\Content\Taxonomies;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\Lock;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LearnPress\Maps;
use RoosterLMS\Import\LearnPress\Reader;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\Lms\LmsWrite;
use RoosterLMS\Import\Lms\RawReader;
use RoosterLMS\Import\Lms\Undo;

defined( 'ABSPATH' ) || exit;

final class CoursesStep extends LpStep {

	public const TAXONOMIES = array( Reader::CATEGORY, Reader::TAG, Taxonomies::COURSE_CATEGORY, Taxonomies::COURSE_TAG );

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
		$page = self::page( Reader::groups( Reader::COURSE, PostTypes::COURSE, $this->opts( $c ) ), $after, $limit );
		if ( array() === $page ) {
			return array();
		}
		$homes    = array_keys( $page );
		$posts    = Reader::posts( $homes );
		$meta     = Reader::meta( $homes, Reader::COURSE_META );
		$teachers = Reader::meta_all( $homes, array( '_lp_co_teacher' ) );
		$out      = array();
		foreach ( $page as $home => $group ) {
			$m            = $meta[ $home ] ?? array();
			$out[ $home ] = array(
				'members'    => $group->members,
				'author'     => (int) ( $posts[ $home ]['author'] ?? 0 ),
				'teachers'   => Reader::id_list( $teachers[ $home ]['_lp_co_teacher'] ?? array() ),
				'level'      => LevelsStep::slug( $m['_lp_level'] ?? '' ),
				'price'      => RawReader::str( $m['_lp_regular_price'] ?? '' ) ?: RawReader::str( $m['_lp_price'] ?? '' ),
				'sale'       => RawReader::str( $m['_lp_sale_price'] ?? '' ),
				'duration'   => RawReader::str( $m['_lp_duration'] ?? '' ),
				'block'      => Reader::yes( $m['_lp_block_expire_duration'] ?? '' ),
				'capacity'   => RawReader::int( $m['_lp_max_students'] ?? 0 ),
				'retakes'    => RawReader::int( $m['_lp_retake_count'] ?? 0 ),
				'featured'   => Reader::yes( $m['_lp_featured'] ?? '' ),
				'external'   => RawReader::str( $m['_lp_external_link_buy_course'] ?? '' ),
				'evaluation' => strtolower( RawReader::str( $m['_lp_course_result'] ?? '' ) ),
				'condition'  => RawReader::str( $m['_lp_passing_condition'] ?? '' ),
				'open'       => Reader::yes( $m['_lp_no_required_enroll'] ?? '' ),
			);
		}
		return $out;
	}

	public static function completion( string $evaluation, string $condition ): array {
		$percent = is_numeric( $condition ) ? max( 1, min( 100, (int) round( (float) $condition ) ) ) : 100;
		switch ( $evaluation ) {
			case '':
			case 'evaluate_lesson':
			case 'evaluate_lessons':
				return 100 === $percent ? array( CompletionRule::ALL_REQUIRED, 100, false ) : array( CompletionRule::PERCENT, $percent, false );
			case 'evaluate_final_quiz':
				return array( CompletionRule::FINAL_QUIZ, 100, false );
			default:
				return array( CompletionRule::PERCENT, $percent, true );
		}
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		Lock::shared( CategoryTaxonomy::COURSE->lock_name() );
		$posts = array_map( 'intval', array_values( (array) $data['members'] ) );
		$this->adopt_posts( $c, $posts, PostTypes::COURSE, self::TAXONOMIES );
		$course = Services::courses()->register_group( ObjectType::COURSE, (array) $data['members'], (int) $key, $c->actor );
		foreach ( $posts as $post ) {
			clean_post_cache( $post );
		}
		Services::course_repo()->forget( array( $course ), $posts );
		$price = (float) ( is_numeric( $data['price'] ) ? $data['price'] : 0 );
		$sale  = (float) ( is_numeric( $data['sale'] ) ? $data['sale'] : 0 );
		if ( $data['open'] ) {
			$policy = EnrolPolicy::OPEN;
			$this->finding( $c, 'no_required_enroll', ImportObject::COURSE, $course );
		} elseif ( $price > 0 || $sale > 0 ) {
			$policy = EnrolPolicy::PURCHASE;
			$this->finding(
				$c,
				'course_priced',
				ImportObject::COURSE,
				$course,
				array(
					'price' => $price,
					'sale'  => $sale,
				)
			);
		} else {
			$policy = EnrolPolicy::OPEN;
		}
		list( $rule, $percent, $approx ) = self::completion( (string) $data['evaluation'], (string) $data['condition'] );
		if ( $approx ) {
			$this->finding( $c, 'completion_rule_approximated', ImportObject::COURSE, $course, array( 'rule' => sanitize_key( (string) $data['evaluation'] ) ) );
		}
		Services::courses()->update_settings( $course, new CourseSettings( CourseVisibility::PUBLIC, $policy, $rule, $percent ), $c->actor );
		$seconds = Reader::seconds( $data['duration'] );
		$days    = $data['block'] && null !== $seconds ? min( 65535, (int) ceil( $seconds / DAY_IN_SECONDS ) ) : 0;
		$level   = '' !== $data['level'] ? $this->entry( $c, 'level', (string) $data['level'] ) : null;
		if ( '' !== $data['level'] && null === $level && '' !== ( LevelsStep::MAP[ $data['level'] ] ?? 'x' ) ) {
			$this->finding( $c, 'level_unmapped', ImportObject::COURSE, $course );
		}
		Db::query(

				'UPDATE %i SET level_id = NULLIF(%d, 0), is_featured = %d, capacity = %d, access_days = NULLIF(%d, 0), duration_label = %s WHERE id = %d',
				Db::table( 'courses' ),
				null === $level ? 0 : $level->object_id,
				$data['featured'] ? 1 : 0,
				(int) $data['capacity'],
				$days,
				Reader::duration_label( $data['duration'] ),
				$course

		);
		if ( (int) $data['retakes'] > 0 ) {
			$this->finding( $c, 'course_retakes', ImportObject::COURSE, $course, array( 'retakes' => (int) $data['retakes'] ) );
		}
		if ( '' !== $data['external'] ) {
			$this->finding( $c, 'external_buy_link', ImportObject::COURSE, $course );
		}
		$this->staff( $course, array_merge( array( (int) $data['author'] ), (array) $data['teachers'] ) );
		Services::course_repo()->forget( array( $course ) );
		return new LmsWrite( ImportObject::COURSE, $course );
	}

	private function staff( int $course, array $users ): void {
		global $wpdb;
		$users  = array_values( array_unique( array_filter( array_map( 'intval', $users ) ) ) );
		$exists = RawReader::existing_users( $users );
		$users  = array_values( array_filter( $users, static fn( int $id ): bool => isset( $exists[ $id ] ) ) );
		Db::query( 'DELETE FROM %i WHERE course_id = %d AND role IN (%d, %d)', Db::table( 'course_staff' ), $course, StaffRole::PRINCIPAL->value, StaffRole::INSTRUCTOR->value );
		$values = array();
		foreach ( $users as $index => $user ) {
			$values[] = SqlPart::of( '(%d, %d, %d, %d)', $course, $user, ( 0 === $index ? StaffRole::PRINCIPAL : StaffRole::INSTRUCTOR )->value, $index + 1 );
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

	protected function unwrite( ImportContext $c, array $entries ): array {
		$ids   = array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries );
		$posts = array_map( static fn( LedgerEntry $e ): int => (int) $e->source_key, $entries );
		foreach ( Maps::posts_of( ObjectType::COURSE, $ids ) as $list ) {
			$posts = array_merge( $posts, $list );
		}
		$done = Undo::delete_courses( $ids );
		$this->restore_posts( $c, $posts );
		Reader::forget();
		return array_values( array_unique( array_merge( $done, $ids ) ) );
	}
}

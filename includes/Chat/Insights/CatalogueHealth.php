<?php

namespace RoosterLMS\Chat\Insights;

use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Data\Db;

defined( 'ABSPATH' ) || exit;

final class CatalogueHealth extends Report {

	private const DRAFT_DAYS = 60;

	public static function name(): string {
		return 'catalogue-health';
	}

	public static function label(): string {
		return __( 'Catalogue health', 'rooster-lms' );
	}

	public static function description(): string {
		return 'The catalogue\'s health: published courses without lessons, courses sold at checkout without an offer on sale (no price), courses without a category, courses with no enrolment at all, courses announced as coming soon whose launch date has passed, and course drafts not published for more than draft_days days (default 60). Each list names the courses with their course_id. Answers "which courses have no lessons, no price or no category", "which courses are drafts for more than 60 days", "which courses have no enrolments".';
	}

	public static function all_time_by_default(): bool {
		return true;
	}

	public static function properties(): array {
		return array(
			'draft_days' => array(
				'type'        => 'integer',
				'minimum'     => 1,
				'description' => 'A draft older than this many days is stale (default 60).',
			),
		);
	}

	public function run( array $input ): array {
		global $wpdb;
		$limit  = $this->limit( $input );
		$days   = max( 1, (int) ( $input['draft_days'] ?? self::DRAFT_DAYS ) );
		$lists  = array(
			'without_lessons'     => Db::col( 'SELECT c.id FROM %i c WHERE c.state = 1 AND NOT EXISTS (SELECT 1 FROM %i i JOIN %i u ON u.id = i.unit_id AND u.state = 1 WHERE i.course_id = c.id AND i.state = 1) ORDER BY c.id LIMIT %d', Db::table( 'courses' ), Db::table( 'items' ), Db::table( 'units' ), $limit ),
			'sold_without_offer'  => Db::col( 'SELECT c.id FROM %i c WHERE c.state = 1 AND c.enrol_policy = 4 AND NOT EXISTS (SELECT 1 FROM %i o WHERE o.target_type IN (1, 2, 3) AND o.target_id = c.id AND o.state = 1) ORDER BY c.id LIMIT %d', Db::table( 'courses' ), Db::table( 'offers' ), $limit ),
			'without_category'    => Db::col( 'SELECT c.id FROM %i c WHERE c.state = 1 AND NOT EXISTS (SELECT 1 FROM %i co WHERE co.object_type = %d AND co.object_id = c.id) ORDER BY c.id LIMIT %d', Db::table( 'courses' ), Db::table( 'category_objects' ), ObjectType::COURSE->value, $limit ),
			'without_enrolments'  => Db::col( 'SELECT c.id FROM %i c WHERE c.state = 1 AND NOT EXISTS (SELECT 1 FROM %i e WHERE e.course_id = c.id) ORDER BY c.id LIMIT %d', Db::table( 'courses' ), Db::table( 'enrolments' ), $limit ),
			'coming_soon_overdue' => Db::col( 'SELECT c.id FROM %i c WHERE c.state = 1 AND c.coming_soon_flags > 0 AND c.available_from IS NOT NULL AND c.available_from < %s ORDER BY c.available_from LIMIT %d', Db::table( 'courses' ), self::now(), $limit ),
		);
		$drafts = Db::rows(
			'SELECT p.ID, p.post_title, p.post_modified_gmt FROM %i p WHERE p.post_type = %s AND p.post_status IN (%s, %s) AND p.post_modified_gmt < %s ORDER BY p.post_modified_gmt ASC LIMIT %d',
			$wpdb->posts,
			PostTypes::COURSE,
			'draft',
			'pending',
			self::days_from_now( -$days ),
			$limit
		);
		$all    = array();
		foreach ( $lists as $ids ) {
			foreach ( $ids as $id ) {
				$all[] = (int) $id;
			}
		}
		$titles = $this->course_titles( $all );
		$out    = array();
		foreach ( $lists as $key => $ids ) {
			$out[ $key ] = array_map(
				static fn( $id ): array => array(
					'course_id' => (int) $id,
					'course'    => $titles[ (int) $id ] ?? '',
				),
				array_values( $ids )
			);
		}
		$out['stale_drafts'] = array_map(
			static fn( array $r ): array => array(
				'post_id'       => (int) $r['ID'],
				'course'        => (string) $r['post_title'],
				'last_modified' => self::local_day( $r['post_modified_gmt'] ),
			),
			$drafts
		);
		return array(
			'today'      => \RoosterLMS\Core\Clock::site_today(),
			'draft_days' => $days,
			'lists'      => $out,
			'note'       => 'Each list holds at most limit rows. sold_without_offer: enrolment by purchase but no active offer (no product on sale). Stale drafts are course posts (post_id), not yet courses with a course_id.',
		);
	}
}

<?php

namespace RoosterLMS\Import\LearnPress;

use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Data\Db;
use RoosterLMS\Import\Lms\Checker;
use RoosterLMS\Import\Lms\LmsSource;
use RoosterLMS\Import\Lms\RawReader;
use RoosterLMS\Progress\ProgressStatus;

defined( 'ABSPATH' ) || exit;

final class CheckerRows {

	public static function rows(): array {
		global $wpdb;
		$options = LmsSource::options( array() );
		$ledger  = static fn( string $type ): int => (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE source_lms = %s AND source_type = %s', Db::table( 'import_map' ), Reader::SOURCE, $type );
		$out     = array();

		$courses = Reader::groups( Reader::COURSE, PostTypes::COURSE, $options );
		$out[]   = Checker::row( 'learnpress:courses', count( $courses ), $ledger( 'course' ) );
		$homes   = array_map( static fn( $g ): int => $g->home, $courses );
		$imported = array_keys( array_filter( Maps::courses( $homes ) ) );

		$sections = 0;
		foreach ( Reader::sections( $imported ) as $list ) {
			$sections += count( $list );
		}
		$out[] = Checker::row( 'learnpress:sections', $sections, $ledger( 'sec' ) );

		$placed = array();
		$ids    = array();
		foreach ( Reader::sections( $imported ) as $list ) {
			foreach ( $list as $s ) {
				$ids[] = $s['id'];
			}
		}
		foreach ( Reader::section_items( $ids ) as $list ) {
			foreach ( $list as $item ) {
				$placed[ $item['item'] ] = true;
			}
		}
		$types = Reader::original_types( array_keys( $placed ) );
		foreach ( array( Reader::LESSON => 'lessons', Reader::QUIZ => 'quizzes', Reader::ASSIGNMENT => 'assignments' ) as $type => $label ) {
			$homes_of = array();
			$index    = Reader::index( Reader::groups( $type, Reader::QUIZ === $type ? PostTypes::QUIZ : PostTypes::LESSON, $options ) );
			foreach ( $types as $post => $t ) {
				if ( $t === $type && isset( $index[ $post ] ) ) {
					$homes_of[ $index[ $post ]->home ] = true;
				}
			}
			$units = 0;
			if ( array() !== $homes_of ) {
				$units = (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE source_lms = %s AND source_type = %s AND source_key IN (' . implode( ',', array_fill( 0, count( $homes_of ), '%s' ) ) . ')', array_merge( array( Db::table( 'import_map' ), Reader::SOURCE, 'unit' ), array_map( 'strval', array_keys( $homes_of ) ) ) );
			}
			$out[] = Checker::row( 'learnpress:' . $label, count( $homes_of ), $units );
			$out[] = self::warn( 'learnpress:' . $label . '_outside_courses', max( 0, count( Reader::groups( $type, Reader::QUIZ === $type ? PostTypes::QUIZ : PostTypes::LESSON, $options ) ) - count( $homes_of ) ) );
		}

		if ( RawReader::has_table( Reader::USER_ITEMS ) ) {
			$table = $wpdb->prefix . Reader::USER_ITEMS;
			$map   = Db::table( 'object_posts' );
			$pairs = (int) Db::value( 'SELECT COUNT(DISTINCT ui.user_id, op.object_id) FROM %i ui JOIN %i op ON op.post_id = ui.item_id AND op.object_type = %d JOIN %i u ON u.ID = ui.user_id WHERE ui.item_type = %s', $table, $map, ObjectType::COURSE->value, $wpdb->users, Reader::COURSE );
			$out[] = Checker::row( 'learnpress:enrolments', $pairs, $ledger( 'enrol' ) );
			$out[] = self::warn( 'learnpress:enrolments_course_not_imported', (int) Db::value( 'SELECT COUNT(*) FROM %i ui LEFT JOIN %i op ON op.post_id = ui.item_id AND op.object_type = %d WHERE ui.item_type = %s AND op.post_id IS NULL', $table, $map, ObjectType::COURSE->value, Reader::COURSE ) );
			$out[] = self::warn( 'learnpress:rows_of_deleted_users', (int) Db::value( 'SELECT COUNT(*) FROM %i ui LEFT JOIN %i u ON u.ID = ui.user_id WHERE u.ID IS NULL', $table, $wpdb->users ) );
			$periods = (int) Db::value( 'SELECT COUNT(*) - COUNT(DISTINCT ui.user_id, op.object_id) FROM %i ui JOIN %i op ON op.post_id = ui.item_id AND op.object_type = %d JOIN %i u ON u.ID = ui.user_id WHERE ui.item_type = %s', $table, $map, ObjectType::COURSE->value, $wpdb->users, Reader::COURSE );
			$cycles  = (int) Db::value( 'SELECT COUNT(*) FROM %i p JOIN %i e ON e.user_id = p.user_id AND e.course_id = p.course_id AND p.cycle < e.cycle JOIN %i m ON m.object_id = e.id AND m.source_lms = %s AND m.source_type = %s', Db::table( 'progress' ), Db::table( 'enrolments' ), Db::table( 'import_map' ), Reader::SOURCE, 'progress' );
			$out[]   = Checker::row( 'learnpress:retake_periods', $periods, $cycles );
			$out[]   = self::warn( 'learnpress:items_without_period', (int) Db::value( 'SELECT COUNT(*) FROM %i ui LEFT JOIN %i p ON p.user_item_id = ui.parent_id WHERE ui.item_type IN (%s, %s, %s) AND ui.parent_id > 0 AND p.user_item_id IS NULL', $table, $table, Reader::LESSON, Reader::QUIZ, Reader::ASSIGNMENT ) );
			if ( RawReader::has_table( Reader::RESULTS ) ) {
				$out[] = Checker::row( 'learnpress:attempts', (int) Db::value( 'SELECT COUNT(*) FROM %i r JOIN %i ui ON ui.user_item_id = r.user_item_id JOIN %i u ON u.ID = ui.user_id WHERE ui.item_type = %s', $wpdb->prefix . Reader::RESULTS, $table, $wpdb->users, Reader::QUIZ ), $ledger( 'res' ) );
			}
			$out[] = Checker::row( 'learnpress:submissions', (int) Db::value( 'SELECT COUNT(*) FROM %i ui JOIN %i u ON u.ID = ui.user_id WHERE ui.item_type = %s', $table, $wpdb->users, Reader::ASSIGNMENT ), $ledger( 'submission' ) );
		}
		$certified = (int) Db::value( 'SELECT COUNT(*) FROM %i p JOIN %i c ON c.id = p.course_id AND c.certificate_tpl_id IS NOT NULL JOIN %i e ON e.user_id = p.user_id AND e.course_id = p.course_id JOIN %i m ON m.object_id = e.id AND m.source_lms = %s AND m.source_type = %s WHERE p.status = %d', Db::table( 'progress' ), Db::table( 'courses' ), Db::table( 'enrolments' ), Db::table( 'import_map' ), Reader::SOURCE, 'progress', ProgressStatus::COMPLETED->value );
		$out[]     = Checker::row( 'learnpress:certificates', $options['issue_certificates'] ? $certified : 0, $ledger( 'cert' ) );
		$posts     = array();
		foreach ( $courses as $group ) {
			$posts = array_merge( $posts, $group->ids() );
		}
		if ( array() !== $posts ) {
			$reviews = (int) Db::value( "SELECT COUNT(*) FROM %i WHERE comment_type = %s AND comment_approved IN ('0', '1') AND comment_post_ID IN (" . implode( ',', array_fill( 0, count( $posts ), '%d' ) ) . ')', array_merge( array( $wpdb->comments, 'review' ), $posts ) );
			$out[]   = Checker::row( 'learnpress:reviews', $reviews, $ledger( 'review' ) );
		}
		$orders = RawReader::post_counts( array( Reader::ORDER ), $options );
		$out[]  = Checker::row( 'learnpress:orders', 'none' === $options['import_orders'] ? 0 : array_sum( array_filter( $orders, static fn( $k ): bool => ! str_starts_with( (string) $k, 'skipped:' ), ARRAY_FILTER_USE_KEY ) ), $ledger( 'order' ) );
		$multi  = 0;
		foreach ( Reader::buyers( array_map( 'intval', Db::col( 'SELECT ID FROM %i WHERE post_type = %s', $wpdb->posts, Reader::ORDER ) ) ) as $buyers ) {
			$multi += count( $buyers ) > 1 ? 1 : 0;
		}
		$out[] = self::warn( 'learnpress:orders_multi_buyer', $multi );
		$out[] = self::warn( 'learnpress:question_placeholders', $ledger( 'placeholder' ) );
		$out[] = self::warn( 'learnpress:coupons_not_imported', (int) array_sum( RawReader::post_counts( array( Reader::COUPON ), $options ) ) );
		$out[] = self::warn( 'learnpress:collections_not_imported', (int) array_sum( RawReader::post_counts( array( Reader::COLLECTION ), $options ) ) );
		return $out;
	}

	private static function warn( string $check, int $n ): array {
		return array(
			'check'    => $check,
			'expected' => 0,
			'actual'   => $n,
			'ok'       => $n > 0 ? 'warn' : 'yes',
		);
	}
}

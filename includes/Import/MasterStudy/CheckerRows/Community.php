<?php

namespace RoosterLMS\Import\MasterStudy\CheckerRows;

use RoosterLMS\Data\Db;
use RoosterLMS\Import\MasterStudy\Schema;
use RoosterLMS\Import\MasterStudy\Site;
use RoosterLMS\Import\MasterStudy\Steps\DiscussionsStep;
use RoosterLMS\Import\MasterStudy\Steps\MessagesStep;
use RoosterLMS\Import\MasterStudy\Steps\ReviewsStep;
use RoosterLMS\Import\MasterStudy\Steps\WaitlistStep;
use RoosterLMS\Import\MasterStudy\Steps\WishlistStep;

defined( 'ABSPATH' ) || exit;

final class Community {

	public static function rows( Site $site ): array {
		$messages = ( new MessagesStep( $site ) )->source_counts();
		$source   = $messages['conversations'] + $messages['messages'];
		return array(
			self::row( 'ma_k_reviews', self::reviews( $site ), self::ledger( ReviewsStep::TYPE ) ),
			self::row( 'ma_k_discussions', self::discussions( $site ), self::ledger( DiscussionsStep::TYPE ) ),
			self::row( 'ma_k_waitlist', self::waitlist( $site ), self::ledger( WaitlistStep::TYPE ) ),
			self::row( 'ma_k_wishlist', self::wishlist( $site ), self::ledger( WishlistStep::TYPE ) ),
			array(
				'check'    => 'ma_k_messages_not_imported',
				'expected' => $source,
				'actual'   => 0,
				'ok'       => 0 === $source ? 'yes' : 'no',
			),
		);
	}

	private static function row( string $check, int $expected, int $actual ): array {
		return array(
			'check'    => $check,
			'expected' => $expected,
			'actual'   => $actual,
			'ok'       => $expected === $actual ? 'yes' : 'no',
		);
	}

	private static function ledger( string $type ): int {
		return (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE source_lms = %s AND source_type = %s', Db::table( 'import_map' ), Schema::SOURCE, $type );
	}

	private static function reviews( Site $site ): int {
		$n     = 0;
		$after = 0;
		do {
			$rows = ReviewsStep::rows( $after, 500 );
			if ( array() === $rows ) {
				break;
			}
			$after = (int) end( $rows )['ID'];
			list( $meta, $courses, $users, $langs ) = ReviewsStep::lookups( $site, $rows );
			foreach ( $rows as $row ) {
				$n += '' === ReviewsStep::map( $row, $meta, $courses, $users, $langs, $site->default_lang() )['skip'] ? 1 : 0;
			}
		} while ( true );
		return $n;
	}

	private static function discussions( Site $site ): int {
		$n     = 0;
		$after = 0;
		do {
			$rows = DiscussionsStep::rows( $after, 500 );
			if ( array() === $rows ) {
				break;
			}
			$after = (int) end( $rows )['comment_ID'];
			list( $units, $place, $users, $langs, $members, $roots ) = DiscussionsStep::lookups( $site, $rows );
			foreach ( $rows as $row ) {
				$n += '' === DiscussionsStep::map( $row, $units, $place, $users, $langs, $members, $roots )['skip'] ? 1 : 0;
			}
		} while ( true );
		return $n;
	}

	private static function waitlist( Site $site ): int {
		$seen  = array();
		$after = 0;
		do {
			$rows = WaitlistStep::rows( $after, 200 );
			if ( array() === $rows ) {
				break;
			}
			$after   = (int) end( $rows )['meta_id'];
			$courses = $site->course_ids( array_map( static fn( array $r ): int => (int) $r['post_id'], $rows ), false );
			foreach ( $rows as $row ) {
				$course = $courses[ (int) $row['post_id'] ] ?? 0;
				if ( $course <= 0 ) {
					continue;
				}
				foreach ( WaitlistStep::entries_of( (string) $row['meta_value'] ) as $e ) {
					if ( '' !== $e['email'] ) {
						$seen[ $course . ':' . $e['email'] ] = true;
					}
				}
			}
		} while ( true );
		return count( $seen );
	}

	private static function wishlist( Site $site ): int {
		$n     = 0;
		$after = 0;
		do {
			$rows = WishlistStep::rows( $after, 500 );
			if ( array() === $rows ) {
				break;
			}
			$after = (int) end( $rows )['umeta_id'];
			$all   = array();
			foreach ( $rows as $row ) {
				$all = array_merge( $all, WishlistStep::posts_of( (string) $row['meta_value'] ) );
			}
			$courses = $site->course_ids( array_values( array_unique( $all ) ), false );
			foreach ( $rows as $row ) {
				$pairs = array();
				foreach ( WishlistStep::posts_of( (string) $row['meta_value'] ) as $post ) {
					if ( ( $courses[ $post ] ?? 0 ) > 0 ) {
						$pairs[ $courses[ $post ] ] = true;
					}
				}
				$n += count( $pairs );
			}
		} while ( true );
		return $n;
	}
}

<?php

namespace RoosterLMS\Events;

use RoosterLMS\Content\CourseVisibility;
use RoosterLMS\Content\Delivery;
use RoosterLMS\Content\ObjectState;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Core\Clock;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\I18n\Providers;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Live\Occurrence;
use RoosterLMS\Live\Placement;
use RoosterLMS\Live\SessionState;
use RoosterLMS\Venues\Venue;

defined( 'ABSPATH' ) || exit;

final class Facets {

	public const OPTION = 'rooster_lms_events_facets';

	public const TTL = 600;

	public const MONTHS = 12;

	private static bool $planned = false;

	public static function choices( string $lang = '' ): array {
		if ( self::hidden() ) {
			return array(
				'categories' => array(),
				'deliveries' => array(),
				'cities'     => array(),
				'trainers'   => array(),
			);
		}
		$lang   = '' !== $lang ? $lang : Switcher::current();
		$all    = wp_load_alloptions();
		$stored = isset( $all[ self::OPTION ] ) ? maybe_unserialize( $all[ self::OPTION ] ) : null;
		$one    = is_array( $stored ) && is_array( $stored['langs'][ $lang ] ?? null ) ? $stored['langs'][ $lang ] : null;
		if ( null === $one || (int) ( $stored['at'] ?? 0 ) <= Clock::timestamp() - self::TTL ) {
			self::later( $lang );
		}
		$one = is_array( $one ) ? $one : array();
		return array(
			'categories' => array_map( 'strval', (array) ( $one['categories'] ?? array() ) ),
			'deliveries' => array_values( array_map( 'strval', (array) ( $one['deliveries'] ?? array() ) ) ),
			'cities'     => array_values( array_map( 'strval', (array) ( $one['cities'] ?? array() ) ) ),
			'trainers'   => array_map( 'strval', (array) ( $one['trainers'] ?? array() ) ),
		);
	}

	public static function of_courses( array $course_ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $course_ids ) ) ) );
		if ( array() === $ids ) {
			return array();
		}
		$rows = Db::rows(
			SqlPart::of( "SELECT 'c' AS k, fco.object_id AS course, ct.term_id AS id FROM %i fco JOIN %i fcp ON fcp.descendant_id = fco.category_id JOIN %i ct ON ct.category_id = fcp.ancestor_id WHERE fco.object_type = %d AND fco.object_id IN (", Db::table( 'category_objects' ), Db::table( 'category_paths' ), Db::table( 'category_terms' ), ObjectType::COURSE->value )
				->add( SqlPart::in_list( $ids ) )
				->add( ") UNION ALL SELECT 't', fs.course_id, fs.user_id FROM %i fs WHERE fs.course_id IN (", Db::table( 'course_staff' ) )
				->add( SqlPart::in_list( $ids ) )
				->add( ')' )
		);
		$out  = array_fill_keys(
			$ids,
			array(
				'c' => array(),
				't' => array(),
			)
		);
		foreach ( $rows as $row ) {
			$out[ (int) $row['course'] ][ 'c' === (string) $row['k'] ? 'c' : 't' ][] = (int) $row['id'];
		}
		foreach ( $out as $course => $sets ) {
			$out[ $course ] = array(
				'c' => array_values( array_unique( $sets['c'] ) ),
				't' => array_values( array_unique( $sets['t'] ) ),
			);
		}
		return $out;
	}

	public static function hidden(): bool {
		return ! is_user_logged_in() && \RoosterLMS\Domain\Services::visibility()->viewer( 0 )->guest_hidden;
	}

	private static function later( string $lang ): void {
		if ( self::$planned ) {
			return;
		}
		self::$planned = true;
		add_action(
			'shutdown',
			static function () use ( $lang ): void {
				try {
					self::rebuild( $lang );
				} catch ( \RoosterLMS\Data\DbError $e ) {
					unset( $e );
				}
			}
		);
	}

	public static function forget(): void {
		$all = wp_load_alloptions();
		if ( isset( $all[ self::OPTION ] ) ) {
			$stored = maybe_unserialize( $all[ self::OPTION ] );
			if ( is_array( $stored ) && (int) ( $stored['at'] ?? 0 ) > 0 ) {
				$stored['at'] = 0;
				update_option( self::OPTION, $stored, true );
			}
		}
	}

	public static function rebuild( string $lang ): array {
		global $wpdb;
		$now     = gmdate( 'Y-m-d H:i:s', Clock::timestamp() );
		$until   = gmdate( 'Y-m-d H:i:s', Clock::timestamp() + self::MONTHS * 31 * DAY_IN_SECONDS );
		$base    = SqlPart::of(
			' FROM %i s JOIN %i c ON c.id = s.course_id AND c.state = %d AND c.visibility = %d WHERE s.state = %d AND s.placement IN (%d, %d) AND s.orgs_only = 0 AND EXISTS ( SELECT 1 FROM %i fo WHERE fo.session_id = s.id AND fo.state = %d AND fo.starts_at > %s AND fo.starts_at < %s )',
			Db::table( 'live_sessions' ),
			Db::table( 'courses' ),
			ObjectState::ACTIVE->value,
			CourseVisibility::PUBLIC->value,
			SessionState::ACTIVE->value,
			Placement::LESSON->value,
			Placement::ACTIVITY->value,
			Db::table( 'live_occurrences' ),
			Occurrence::SCHEDULED,
			$now,
			$until
		);
		$parts   = array(
			SqlPart::of( "( SELECT DISTINCT 'c' AS k, ct.term_id AS id, t.name AS label, ct.lang AS lang FROM %i fco JOIN %i fcp ON fcp.descendant_id = fco.category_id JOIN %i ct ON ct.category_id = fcp.ancestor_id JOIN %i t ON t.term_id = ct.term_id WHERE fco.object_type = %d AND fco.object_id IN ( SELECT s.course_id", Db::table( 'category_objects' ), Db::table( 'category_paths' ), Db::table( 'category_terms' ), $wpdb->terms, ObjectType::COURSE->value )->add( $base )->add( ' ) )' ),
			SqlPart::of( "( SELECT DISTINCT 'd' AS k, s.delivery AS id, '' AS label, '' AS lang" )->add( $base )->add( ' )' ),
			SqlPart::of( "( SELECT DISTINCT 'v' AS k, 0 AS id, fv.city AS label, '' AS lang FROM %i fv WHERE fv.state = %d AND fv.city <> '' AND fv.id IN ( SELECT COALESCE( s.venue_id, c.venue_id )", Db::table( 'venues' ), Venue::ACTIVE )->add( $base )->add( ' ) )' ),
			SqlPart::of( "( SELECT DISTINCT 't' AS k, fu.ID AS id, fu.display_name AS label, '' AS lang FROM %i fs JOIN %i fu ON fu.ID = fs.user_id WHERE fs.course_id IN ( SELECT s.course_id", Db::table( 'course_staff' ), $wpdb->users )->add( $base )->add( ' ) )' ),
		);
		$rows    = Db::rows( SqlPart::of( 'SELECT /* outside-tx */ * FROM ( ' )->add( SqlPart::join( ' UNION ALL ', $parts ) )->add( ' ) f' ) );
		$default = Providers::current()->default_language();
		$cats    = array();
		$out     = array(
			'categories' => array(),
			'deliveries' => array(),
			'cities'     => array(),
			'trainers'   => array(),
		);
		foreach ( $rows as $row ) {
			$label = trim( html_entity_decode( (string) $row['label'], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			switch ( (string) $row['k'] ) {
				case 'c':
					$cats[ (string) $row['lang'] ][ (int) $row['id'] ] = $label;
					break;
				case 'd':
					$case = Delivery::tryFrom( (int) $row['id'] );
					if ( null !== $case && Delivery::SELF_PACED !== $case ) {
						$out['deliveries'][] = $case->slug();
					}
					break;
				case 'v':
					$out['cities'][] = $label;
					break;
				default:
					$out['trainers'][ (int) $row['id'] ] = $label;
			}
		}
		$out['categories'] = $cats[ $lang ] ?? $cats[ $default ] ?? $cats[''] ?? ( array() === $cats ? array() : reset( $cats ) );
		natcasesort( $out['categories'] );
		natcasesort( $out['trainers'] );
		$out['cities'] = array_values( array_unique( $out['cities'] ) );
		natcasesort( $out['cities'] );
		$out['cities']            = array_values( $out['cities'] );
		$out['deliveries']        = array_values( array_unique( $out['deliveries'] ) );
		$all                      = wp_load_alloptions();
		$stored                   = isset( $all[ self::OPTION ] ) ? maybe_unserialize( $all[ self::OPTION ] ) : array();
		$stored                   = is_array( $stored ) ? $stored : array();
		$fresh                    = (int) ( $stored['at'] ?? 0 ) > Clock::timestamp() - self::TTL;
		$stored                   = array(
			'at'    => Clock::timestamp(),
			'langs' => ( $fresh ? (array) ( $stored['langs'] ?? array() ) : array() ),
		);
		$stored['langs'][ $lang ] = $out;
		update_option( self::OPTION, $stored, true );
		self::$planned = false;
		return $out;
	}
}

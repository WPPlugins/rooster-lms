<?php

namespace RoosterLMS\S1b;

use RoosterLMS\Content\Delivery;
use RoosterLMS\Content\ObjectState;
use RoosterLMS\Data\Db;
use RoosterLMS\Live\SessionState;
use RoosterLMS\Venues\Venue;

defined( 'ABSPATH' ) || exit;

final class Catalogue {

	public const ARG_DELIVERY = 'rl_delivery';
	public const ARG_MONTH    = 'rl_month';
	public const ARG_CITY     = 'rl_city';

	public const OPTION = 'rooster_lms_catalogue_facets';

	public const TTL = 600;

	public const MONTHS = 6;

	private static bool $planned = false;

	public static function from_request(): array {
		$text     = static function ( string $key ): string {
			$raw = \RoosterLMS\UI\TableRequest::get( $key );
			return is_scalar( $raw ) ? sanitize_text_field( (string) $raw ) : '';
		};
		$delivery = sanitize_key( $text( self::ARG_DELIVERY ) );
		$month    = $text( self::ARG_MONTH );
		$city     = $text( self::ARG_CITY );
		return array(
			'delivery' => null !== Delivery::from_slug( $delivery ) ? $delivery : '',
			'month'    => 1 === preg_match( '/^\d{4}-(0[1-9]|1[0-2])$/', $month ) ? $month : '',
			'city'     => mb_substr( trim( $city ), 0, 100 ),
		);
	}

	public static function month_range( string $month ): ?array {
		if ( 1 !== preg_match( '/^\d{4}-(0[1-9]|1[0-2])$/', $month ) ) {
			return null;
		}
		$start = \DateTimeImmutable::createFromFormat( '!Y-m-d', $month . '-01', wp_timezone() );
		if ( false === $start ) {
			return null;
		}
		$utc = new \DateTimeZone( 'UTC' );
		return array( $start->setTimezone( $utc )->format( 'Y-m-d H:i:s' ), $start->modify( '+1 month' )->setTimezone( $utc )->format( 'Y-m-d H:i:s' ) );
	}

	public static function facts( array $course_ids ): array {
		$course_ids = array_values( array_unique( array_filter( array_map( 'intval', $course_ids ), static fn( int $id ): bool => $id > 0 ) ) );
		if ( array() === $course_ids ) {
			return array();
		}
		$choices = self::choices();
		if ( array() === $choices['deliveries'] && ! $choices['capacity'] ) {
			return array();
		}
		$rows = Db::rows(
			'SELECT c.id, c.delivery, c.capacity, v.city, cs.learners FROM %i c LEFT JOIN %i v ON v.id = c.venue_id LEFT JOIN %i cs ON cs.course_id = c.id WHERE c.id IN (' . implode( ',', array_fill( 0, count( $course_ids ), '%d' ) ) . ') AND ( c.delivery <> %d OR c.capacity > 0 )',
			array_merge( array( Db::table( 'courses' ), Db::table( 'venues' ), Db::table( 'course_stats' ) ), $course_ids, array( Delivery::SELF_PACED->value ) )
		);
		$out  = array();
		foreach ( $rows as $row ) {
			$capacity                = (int) $row['capacity'];
			$out[ (int) $row['id'] ] = array(
				'delivery' => Delivery::tryFrom( (int) $row['delivery'] ) ?? Delivery::SELF_PACED,
				'city'     => (string) ( $row['city'] ?? '' ),
				'left'     => $capacity > 0 ? max( 0, $capacity - (int) ( $row['learners'] ?? 0 ) ) : null,
			);
		}
		return $out;
	}

	public static function badges( array $facts, bool $delivery = true ): array {
		$out = array();
		foreach ( $facts as $id => $f ) {
			$html = CourseFront::badges( $delivery ? $f['delivery'] : Delivery::SELF_PACED, $f['city'], $f['left'] );
			if ( '' !== $html ) {
				\RoosterLMS\UI\Assets::enqueue_part( \RoosterLMS\UI\Assets::SCHEDULE );
				$out[ (int) $id ] = '<p class="rooster-lms-card__badges">' . $html . '</p>';
			}
		}
		return $out;
	}

	public static function delivery( array $facts ): array {
		$out = array();
		foreach ( $facts as $id => $f ) {
			$words = CourseFront::delivery_words( $f['delivery'], $f['city'] );
			if ( '' !== $words ) {
				$out[ (int) $id ] = $words;
			}
		}
		return $out;
	}

	public static function choices(): array {
		$stored = Module::autoloaded( self::OPTION );
		$valid  = is_array( $stored ) && isset( $stored['at'], $stored['deliveries'], $stored['cities'], $stored['capacity'] );
		if ( ! $valid || (int) $stored['at'] <= time() - self::TTL ) {
			self::later();
		}
		return array(
			'deliveries' => $valid ? array_values( array_map( 'strval', (array) $stored['deliveries'] ) ) : array(),
			'cities'     => $valid ? array_values( array_map( 'strval', (array) $stored['cities'] ) ) : array(),
			'capacity'   => $valid && (bool) $stored['capacity'],
		);
	}

	public static function rebuild(): array {
		$capacity   = null !== Db::value( 'SELECT id FROM %i WHERE state = %d AND capacity > 0 LIMIT 1', Db::table( 'courses' ), ObjectState::ACTIVE->value );
		$deliveries = array();
		foreach ( Db::col( 'SELECT DISTINCT delivery FROM %i WHERE state = %d AND delivery <> %d ORDER BY delivery', Db::table( 'courses' ), ObjectState::ACTIVE->value, Delivery::SELF_PACED->value ) as $value ) {
			$case = Delivery::tryFrom( (int) $value );
			if ( null !== $case ) {
				$deliveries[] = $case->slug();
			}
		}
		$cities = array_values(
			array_filter(
				array_map(
					'strval',
					Db::col(

							'SELECT DISTINCT v.city FROM %i v WHERE v.state = %d AND v.city <> %s AND ( EXISTS ( SELECT 1 FROM %i c WHERE c.venue_id = v.id AND c.state = %d ) OR EXISTS ( SELECT 1 FROM %i ls WHERE ls.venue_id = v.id AND ls.state = %d ) ) ORDER BY v.city',
							Db::table( 'venues' ),
							Venue::ACTIVE,
							'',
							Db::table( 'courses' ),
							ObjectState::ACTIVE->value,
							Db::table( 'live_sessions' ),
							SessionState::ACTIVE->value

					)
				)
			)
		);
		$out    = array(
			'deliveries' => $deliveries,
			'cities'     => $cities,
			'capacity'   => $capacity,
		);
		update_option( self::OPTION, array( 'at' => time() ) + $out, true );
		return $out;
	}

	public static function forget(): void {
		self::later();
	}

	public static function rebuild_planned(): void {
		self::$planned = false;
		try {
			self::rebuild();
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}

	private static function later(): void {
		if ( ! self::$planned ) {
			self::$planned = true;
			add_action( 'shutdown', array( self::class, 'rebuild_planned' ) );
		}
	}

	public static function form( array $current ): string {
		$choices = self::choices();
		if ( array() === $choices['deliveries'] && '' === $current['delivery'] . $current['month'] . $current['city'] ) {
			return '';
		}
		$labels   = array(
			Delivery::SELF_PACED->slug() => __( 'Self-paced', 'rooster-lms' ),
			Delivery::ONLINE->slug()     => __( 'Live online', 'rooster-lms' ),
			Delivery::IN_PERSON->slug()  => __( 'In person', 'rooster-lms' ),
			Delivery::HYBRID->slug()     => __( 'Hybrid', 'rooster-lms' ),
		);
		$delivery = array( '' => __( 'Any format', 'rooster-lms' ) );
		foreach ( array_merge( array( Delivery::SELF_PACED->slug() ), $choices['deliveries'] ) as $slug ) {
			$delivery[ $slug ] = $labels[ $slug ] ?? $slug;
		}
		$months = array( '' => __( 'Any date', 'rooster-lms' ) );
		$start  = new \DateTimeImmutable( 'first day of this month', wp_timezone() );
		for ( $i = 0; $i < self::MONTHS; $i++ ) {
			$month                             = $start->modify( '+' . $i . ' month' );
			$months[ $month->format( 'Y-m' ) ] = (string) wp_date( 'F Y', $month->getTimestamp() );
		}
		$cities = array( '' => __( 'Any city', 'rooster-lms' ) );
		foreach ( $choices['cities'] as $city ) {
			$cities[ $city ] = $city;
		}
		if ( '' !== $current['city'] && ! isset( $cities[ $current['city'] ] ) ) {
			$cities[ $current['city'] ] = $current['city'];
		}
		$select = static function ( string $name, string $label, array $options, string $selected ): string {
			$id   = 'rooster-lms-' . str_replace( '_', '-', $name ) . '-' . wp_unique_id();
			$html = '<p class="rooster-lms-field"><label class="screen-reader-text" for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label><select class="rooster-lms-select" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" data-rl-native>';
			foreach ( $options as $value => $text ) {
				$html .= '<option value="' . esc_attr( (string) $value ) . '"' . selected( (string) $value, $selected, false ) . '>' . esc_html( (string) $text ) . '</option>';
			}
			return $html . '</select></p>';
		};
		\RoosterLMS\UI\Assets::enqueue_part( \RoosterLMS\UI\Assets::SCHEDULE );
		$html   = '<form class="rooster-lms-course-grid__s1-filters rooster-lms-report__filters" method="get" action="' . esc_url( \RoosterLMS\Blocks\Request::base() ) . '" role="search" aria-label="' . esc_attr__( 'Filter by format, date and place', 'rooster-lms' ) . '">';
		$html  .= \RoosterLMS\Blocks\Markup::hidden_args( array( self::ARG_DELIVERY, self::ARG_MONTH, self::ARG_CITY, 'rl_page', 'paged' ) );
		$html  .= $select( self::ARG_DELIVERY, __( 'Format', 'rooster-lms' ), $delivery, $current['delivery'] );
		$html  .= $select( self::ARG_MONTH, __( 'Month', 'rooster-lms' ), $months, $current['month'] );
		if ( count( $cities ) > 1 ) {
			$html .= $select( self::ARG_CITY, __( 'City', 'rooster-lms' ), $cities, $current['city'] );
		}
		$html .= '<p><button type="submit" class="rooster-lms-button rooster-lms-button--secondary rooster-lms-button--sm">' . esc_html__( 'Filter', 'rooster-lms' ) . '</button></p>';
		return $html . '</form>';
	}
}

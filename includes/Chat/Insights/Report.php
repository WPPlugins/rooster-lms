<?php

namespace RoosterLMS\Chat\Insights;

use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Core\Clock;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Names;

defined( 'ABSPATH' ) || exit;

abstract class Report {

	public const LIMIT = 20;

	public const LIMIT_MAX = 100;

	abstract public static function name(): string;

	abstract public static function label(): string;

	abstract public static function description(): string;

	abstract public static function properties(): array;

	abstract public function run( array $input ): array;

	public static function all_time_by_default(): bool {
		return false;
	}

	public static function input_schema(): array {
		$shared = array(
			'period' => array(
				'type'        => 'string',
				'enum'        => array( 'this_month', 'last_month', 'this_quarter', 'this_year', 'last_7_days', 'last_30_days', 'last_90_days', 'all' ),
				'description' => 'A named period in the site\'s calendar; from and to override it. Default: ' . ( static::all_time_by_default() ? 'all' : 'this_month' ) . '.',
			),
			'from'   => array(
				'type'        => 'string',
				'description' => 'First day, YYYY-MM-DD in the site\'s time zone.',
			),
			'to'     => array(
				'type'        => 'string',
				'description' => 'Last day (inclusive), YYYY-MM-DD in the site\'s time zone.',
			),
			'limit'  => array(
				'type'        => 'integer',
				'minimum'     => 1,
				'maximum'     => self::LIMIT_MAX,
				'description' => 'Most rows of a list (default ' . self::LIMIT . ').',
			),
		);
		return array(
			'type'                 => 'object',
			'properties'           => array_merge( $shared, static::properties() ),
			'additionalProperties' => true,
		);
	}

	protected static function course_properties(): array {
		return array(
			'course_id' => array(
				'type'        => 'integer',
				'description' => 'One course, by its Rooster course id (course_id in the outputs).',
			),
			'course'    => array(
				'type'        => 'string',
				'description' => 'Courses whose title contains these words (when the id is not known).',
			),
		);
	}

	protected static function org_properties(): array {
		return array(
			'org_id' => array(
				'type'        => 'integer',
				'description' => 'One organisation, by id (org_id in the outputs).',
			),
		);
	}

	protected function period( array $input ): array {
		$zone  = wp_timezone();
		$now   = ( new \DateTimeImmutable( '@' . Clock::timestamp() ) )->setTimezone( $zone );
		$named = (string) ( $input['period'] ?? '' );
		$from  = self::day( $input['from'] ?? '', $zone );
		$to    = self::day( $input['to'] ?? '', $zone );
		if ( null === $from && null === $to ) {
			if ( '' === $named ) {
				$named = static::all_time_by_default() ? 'all' : 'this_month';
			}
			switch ( $named ) {
				case 'all':
					return array(
						'from'     => '1970-01-01 00:00:00',
						'to'       => '2099-12-31 23:59:59',
						'label'    => 'all time',
						'all'      => true,
						'from_day' => '',
						'to_day'   => $now->format( 'Y-m-d' ),
					);
				case 'last_month':
					$from = $now->modify( 'first day of last month' );
					$to   = $now->modify( 'last day of last month' );
					break;
				case 'this_quarter':
					$month = (int) $now->format( 'n' );
					$from  = $now->setDate( (int) $now->format( 'Y' ), $month - ( ( $month - 1 ) % 3 ), 1 );
					$to    = $now;
					break;
				case 'this_year':
					$from = $now->setDate( (int) $now->format( 'Y' ), 1, 1 );
					$to   = $now;
					break;
				case 'last_7_days':
					$from = $now->modify( '-6 days' );
					$to   = $now;
					break;
				case 'last_30_days':
					$from = $now->modify( '-29 days' );
					$to   = $now;
					break;
				case 'last_90_days':
					$from = $now->modify( '-89 days' );
					$to   = $now;
					break;
				case 'this_month':
				default:
					$from = $now->modify( 'first day of this month' );
					$to   = $now;
					break;
			}
		}
		$from = $from ?? $to->modify( '-29 days' );
		$to   = $to ?? $now;
		if ( $from > $to ) {
			list( $from, $to ) = array( $to, $from );
		}
		$start = $from->setTime( 0, 0, 0 )->setTimezone( new \DateTimeZone( 'UTC' ) );
		$end   = $to->setTime( 23, 59, 59 )->setTimezone( new \DateTimeZone( 'UTC' ) );
		return array(
			'from'     => $start->format( 'Y-m-d H:i:s' ),
			'to'       => $end->format( 'Y-m-d H:i:s' ),
			'label'    => $from->format( 'Y-m-d' ) . ' to ' . $to->format( 'Y-m-d' ),
			'all'      => false,
			'from_day' => $from->format( 'Y-m-d' ),
			'to_day'   => $to->format( 'Y-m-d' ),
		);
	}

	protected function previous_period( array $period ): ?array {
		if ( $period['all'] ) {
			return null;
		}
		$from = new \DateTimeImmutable( $period['from'], new \DateTimeZone( 'UTC' ) );
		$to   = new \DateTimeImmutable( $period['to'], new \DateTimeZone( 'UTC' ) );
		$len  = $to->getTimestamp() - $from->getTimestamp() + 1;
		$pf   = $from->modify( '-' . $len . ' seconds' );
		$pt   = $from->modify( '-1 second' );
		return array(
			'from'  => $pf->format( 'Y-m-d H:i:s' ),
			'to'    => $pt->format( 'Y-m-d H:i:s' ),
			'label' => $pf->setTimezone( wp_timezone() )->format( 'Y-m-d' ) . ' to ' . $pt->setTimezone( wp_timezone() )->format( 'Y-m-d' ),
		);
	}

	private static function day( $value, \DateTimeZone $zone ): ?\DateTimeImmutable {
		$value = trim( (string) $value );
		if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ) {
			return null;
		}
		$day = \DateTimeImmutable::createFromFormat( '!Y-m-d', $value, $zone );
		return false === $day ? null : $day;
	}

	protected static function between( string $column, array $period ): SqlPart {
		if ( $period['all'] ) {
			return new SqlPart();
		}
		$parts = explode( '.', $column, 2 );
		$ident = 2 === count( $parts ) ? '%i.%i' : '%i';
		return SqlPart::of( ' AND ' . $ident . ' BETWEEN %s AND %s', ...array_merge( $parts, array( $period['from'], $period['to'] ) ) );
	}

	protected static function offset_seconds(): int {
		return ( new \DateTimeImmutable( '@' . Clock::timestamp() ) )->setTimezone( wp_timezone() )->getOffset();
	}

	protected static function now(): string {
		return Clock::now();
	}

	protected static function days_from_now( int $days ): string {
		return gmdate( 'Y-m-d H:i:s', Clock::timestamp() + $days * DAY_IN_SECONDS );
	}

	protected function limit( array $input, int $fallback = self::LIMIT ): int {
		$limit = (int) ( $input['limit'] ?? $fallback );
		return max( 1, min( self::LIMIT_MAX, $limit > 0 ? $limit : $fallback ) );
	}

	protected function course_ids( array $input ): ?array {
		$id = (int) ( $input['course_id'] ?? 0 );
		if ( $id > 0 ) {
			return null === Services::course_repo()->get( $id ) ? null : array( $id );
		}
		$search = trim( (string) ( $input['course'] ?? '' ) );
		if ( '' === $search ) {
			return array();
		}
		global $wpdb;
		$like = '%' . $wpdb->esc_like( $search ) . '%';
		$ids  = array_map(
			'intval',
			Db::col(
				'SELECT DISTINCT op.object_id FROM %i op JOIN %i p ON p.ID = op.post_id WHERE op.object_type = %d AND p.post_type = %s AND p.post_title LIKE %s ORDER BY op.object_id LIMIT 50',
				Db::table( 'object_posts' ),
				$wpdb->posts,
				ObjectType::COURSE->value,
				PostTypes::COURSE,
				$like
			)
		);
		return array() === $ids ? null : $ids;
	}

	protected function org_id( array $input ): ?int {
		$id = (int) ( $input['org_id'] ?? 0 );
		if ( $id <= 0 ) {
			return 0;
		}
		return null === Services::org_repo()->get( $id ) ? null : $id;
	}

	protected function not_found( string $what ): array {
		return array(
			'error' => 'course' === $what
				? 'No course matches: ask rooster_lms_catalogue_health or rooster_lms_course_completion for the course list and use a course_id from it.'
				: 'No organisation with this id: ask rooster_lms_organisations for the list.',
		);
	}

	protected function course_titles( array $course_ids ): array {
		$course_ids = array_values( array_unique( array_map( 'intval', $course_ids ) ) );
		if ( array() === $course_ids ) {
			return array();
		}
		$out = array();
		foreach ( Services::posts()->titles( ObjectType::COURSE, $course_ids, Names::display_language() ) as $id => $row ) {
			$out[ (int) $id ] = (string) $row['title'];
		}
		return $out;
	}

	protected function unit_titles( array $unit_ids ): array {
		$unit_ids = array_values( array_unique( array_map( 'intval', $unit_ids ) ) );
		if ( array() === $unit_ids ) {
			return array();
		}
		$out = array();
		foreach ( Services::posts()->titles( ObjectType::UNIT, $unit_ids, Names::display_language() ) as $id => $row ) {
			$out[ (int) $id ] = (string) $row['title'];
		}
		return $out;
	}

	protected function org_names( array $org_ids ): array {
		$org_ids = array_values( array_unique( array_map( 'intval', $org_ids ) ) );
		$out     = array();
		if ( in_array( 0, $org_ids, true ) ) {
			$out[0] = __( 'The site (no organisation)', 'rooster-lms' );
		}
		$ids = array_values( array_filter( $org_ids ) );
		if ( array() !== $ids ) {
			foreach ( Services::org_repo()->names( $ids, Names::display_language() ) as $id => $name ) {
				$out[ (int) $id ] = (string) $name;
			}
		}
		return $out;
	}

	public static function learner( int $user_id ): string {
		return 'Learner #' . $user_id;
	}

	protected static function local( ?string $utc ): string {
		if ( null === $utc || '' === $utc ) {
			return '';
		}
		$time = strtotime( $utc . ' UTC' );
		if ( false === $time ) {
			return '';
		}
		$result = wp_date( 'Y-m-d H:i', $time );
		return is_string( $result ) ? $result : '';
	}

	protected static function local_day( ?string $utc ): string {
		return substr( self::local( $utc ), 0, 10 );
	}

	protected static function pct( $part, $whole ): ?float {
		return $whole > 0 ? round( 100 * $part / $whole, 1 ) : null;
	}

	protected function head( array $period ): array {
		return array(
			'period' => $period['label'],
			'today'  => Clock::site_today(),
		);
	}
}

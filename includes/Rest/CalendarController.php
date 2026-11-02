<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Core\Clock;
use RoosterLMS\Events\EventQuery;
use RoosterLMS\Events\FeedRate;
use RoosterLMS\Live\Calendar\CalendarFilters;
use RoosterLMS\Live\Calendar\CalendarPayload;
use RoosterLMS\Live\Calendar\CalendarQuery;
use RoosterLMS\Live\Calendar\CalendarRange;
use RoosterLMS\Live\Calendar\CalendarScope;
use RoosterLMS\Live\ProviderKey;

defined( 'ABSPATH' ) || exit;

class CalendarController extends Controller {

	public const ROUTE = '/live/calendar';

	public const MAX_AGE = 300;

	public const RATE_LIMIT = 240;

	public const RATE_SUBJECT = 'calendar';

	public function register_routes(): void {
		$this->route(
			self::ROUTE,
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'index' ),
					'permission_callback' => array( $this, 'permission' ),
					'args'                => self::args(),
				),
			)
		);
	}

	public static function args(): array {
		$bound = static fn( string $description ): array => Args::schema(
			array(
				'description'       => $description,
				'type'              => 'string',
				'required'          => true,
				'validate_callback' => static fn( $value ): bool => CalendarRange::is_valid_input( $value ),
				'sanitize_callback' => static fn( $value ): string => is_string( $value ) ? trim( $value ) : '',
			)
		);
		$ids   = static fn( string $description ): array => Args::schema(
			array(
				'description' => $description,
				'type'        => 'array',
				'items'       => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
				'maxItems'    => CalendarFilters::MAX_IDS,
			)
		);
		return array(
			'start'      => $bound( __( 'Start of the range (ISO 8601, inclusive).', 'rooster-lms' ) ),
			'end'        => $bound( __( 'End of the range (ISO 8601, exclusive; at most 62 days after the start).', 'rooster-lms' ) ),
			'scope'      => Args::choice( CalendarScope::ALL, CalendarScope::PUBLIC, __( 'Whose calendar: admin (the sessions you may edit), mine (the sessions you may join), public (the showcase), org (an organisation\'s roster).', 'rooster-lms' ) ),
			'org'        => Args::optional_id( __( 'The organisation of scope org; on scope admin, only the sessions limited to it.', 'rooster-lms' ) ),
			'course'     => Args::optional_id( __( 'Only the sessions of this course.', 'rooster-lms' ) ),
			'courses'    => $ids( __( 'Only the sessions of these course posts (the showcase\'s setting).', 'rooster-lms' ) ),
			'provider'   => Args::choice( array_merge( array( '' ), array_map( static fn( ProviderKey $k ): string => $k->slug(), ProviderKey::cases() ) ), '', __( 'Only this provider.', 'rooster-lms' ) ),
			'delivery'   => Args::choice( array_merge( array( '' ), EventQuery::DELIVERIES ), '', __( 'Only this delivery: online, in_person or hybrid.', 'rooster-lms' ) ),
			'venue'      => Args::optional_id( __( 'Only the sessions at this venue.', 'rooster-lms' ) ),
			'category'   => Args::optional_id( __( 'Only the courses of this category term and its subtree.', 'rooster-lms' ) ),
			'categories' => $ids( __( 'Only the courses of these category terms (the showcase\'s setting).', 'rooster-lms' ) ),
			'city'       => Args::schema(
				array(
					'description'       => __( 'Only the sessions in this city.', 'rooster-lms' ),
					'type'              => 'string',
					'maxLength'         => 100,
					'sanitize_callback' => array( Args::class, 'sanitize_text' ),
				)
			),
			'trainer'    => Args::optional_id( __( 'Only the courses of this trainer (a course staff user).', 'rooster-lms' ) ),
			'cancelled'  => Args::boolean( __( 'Cancelled dates too (never on the public scope).', 'rooster-lms' ), false ),
			'lang'       => Args::lang(),
		);
	}

	public function permission( \WP_REST_Request $request ): bool|\WP_Error {
		$scope = self::str( $request, 'scope' );
		return CalendarScope::permission( '' !== $scope ? $scope : CalendarScope::PUBLIC, self::user(), self::int( $request, 'org' ) );
	}

	public function index( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ) {
				$range = CalendarRange::parse( self::str( $request, 'start' ), self::str( $request, 'end' ) );
				if ( null === $range ) {
					return new \WP_Error(
						'rooster_lms_calendar_range',
						/* translators: %d: the most days a calendar range may span. */
						sprintf( __( 'The range must end after it starts and span at most %d days.', 'rooster-lms' ), CalendarRange::MAX_DAYS ),
						array( 'status' => 400 )
					);
				}
				$scope_key = self::str( $request, 'scope' );
				$scope     = new CalendarScope( '' !== $scope_key ? $scope_key : CalendarScope::PUBLIC, self::user(), self::int( $request, 'org' ) );
				if ( $scope->is_public_guest() && ! FeedRate::count( self::RATE_SUBJECT, self::rate_limit() ) ) {
					$response = new \WP_REST_Response(
						array(
							'code'    => 'rooster_lms_rate_limited',
							'message' => __( 'Too many requests. Try again later.', 'rooster-lms' ),
							'data'    => array( 'status' => 429 ),
						),
						429
					);
					$response->header( 'Retry-After', (string) FeedRate::WINDOW );
					$response->header( 'Cache-Control', 'no-store' );
					return $response;
				}
				$filters = CalendarFilters::from_request( $request );
				if ( $filters->cancelled && ! $scope->allows_cancelled() ) {
					$filters = $filters->with( array( 'cancelled' => false ) );
				}
				$body = CalendarPayload::build( new CalendarQuery( $scope, $range, $filters ), $lang, new \DateTimeImmutable( '@' . Clock::timestamp() ) );
				if ( ! $scope->is_public_guest() ) {
					return self::no_store( $body );
				}
				$tag      = '"' . md5( (string) wp_json_encode( $body ) ) . '"';
				$response = new \WP_REST_Response( $body, 200 );
				$response->header( 'Cache-Control', 'public, max-age=' . self::MAX_AGE );
				$response->header( 'ETag', $tag );
				$given = (string) $request->get_header( 'if_none_match' );
				if ( '' !== $given && in_array( $tag, array_map( 'trim', explode( ',', $given ) ), true ) ) {
					$response->set_status( 304 );
					$response->set_data( null );
				}
				return $response;
			}
		);
	}

	public static function rate_limit(): int {
		return max( 1, (int) apply_filters( 'rooster_lms_calendar_rate_limit', self::RATE_LIMIT ) );
	}
}

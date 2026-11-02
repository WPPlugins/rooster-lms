<?php

namespace RoosterLMS\Admin\Plans;

use RoosterLMS\Admin\Notices;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;

defined( 'ABSPATH' ) || exit;

final class PlanNotice {

	public const ARG = 'rl_s1b_notice';

	public const COUNT = 'rl_s1b_n';

	private const SUCCESS = array( 'plan_created', 'plan_saved', 'plans_ordered', 'plan_assigned', 'plan_extended', 'plan_seats', 'plan_cancelled', 'venue_saved', 'venue_archived', 'venue_restored', 'nothing' );

	private const WARNING = array( 'plan_saved_offer_past' );

	public static function of_error( DomainError $e ): string {
		$reason = is_string( $e->data['reason'] ?? null ) ? (string) $e->data['reason'] : '';
		if ( ErrorCode::INVALID === $e->error && '' !== $reason && null !== self::text( 'invalid_' . $reason ) ) {
			return 'invalid_' . $reason;
		}
		return $e->error->value;
	}

	public static function url( string $url, string $key, int $count = 0 ): string {
		$args = array( self::ARG => $key );
		if ( $count > 0 ) {
			$args[ self::COUNT ] = $count;
		}
		return add_query_arg( $args, remove_query_arg( array( self::ARG, self::COUNT, 'rooster_lms_notice' ), $url ) );
	}

	public static function current( bool $with_free = false ): string {
		$key   = \RoosterLMS\Admin\Request::key( self::ARG );
		$count = \RoosterLMS\Admin\Request::int( self::COUNT );
		if ( '' === $key ) {
			$free = $with_free ? \RoosterLMS\Admin\Request::notice() : '';
			return '' === $free ? '' : Notices::html( $free, \RoosterLMS\Admin\Request::notice_counts() );
		}
		$text = self::text( $key, $count );
		if ( null === $text ) {
			$known = ErrorCode::tryFrom( $key );
			$text  = null === $known ? null : $known->message();
		}
		if ( null === $text ) {
			return '';
		}
		return Notices::message_html( in_array( $key, self::SUCCESS, true ) ? 'success' : ( in_array( $key, self::WARNING, true ) ? 'warning' : 'error' ), $text );
	}

	public static function text( string $key, int $count = 0 ): ?string {
		return match ( $key ) {
			'plan_created' => __( 'Plan created. Set it up below, then make it active.', 'rooster-lms' ),
			'plan_saved' => __( 'Plan saved.', 'rooster-lms' ),
			'plan_saved_offer_past' => __( 'Plan saved. The offer\'s end is not in the future: the offer is over (grids that hide ended offers no longer show it).', 'rooster-lms' ),
			'plans_ordered' => __( 'Order saved.', 'rooster-lms' ),
			'plan_assigned' => __( 'Plan assigned.', 'rooster-lms' ),
			'plan_extended' => __( 'Plan extended.', 'rooster-lms' ),
			'plan_seats' => __( 'Seats saved.', 'rooster-lms' ),
			'plan_cancelled' => __( 'Plan cancelled. Its courses are suspended; progress and certificates are kept.', 'rooster-lms' ),
			'venue_saved' => __( 'Venue saved.', 'rooster-lms' ),
			'venue_archived' => __( 'Venue archived.', 'rooster-lms' ),
			'venue_restored' => __( 'Venue restored.', 'rooster-lms' ),
			'nothing' => __( 'Nothing changed.', 'rooster-lms' ),
			'user_not_found' => __( 'No user has that ID or e-mail address.', 'rooster-lms' ),
			'invalid_seats' => $count > 0
				/* translators: %s: number of people in the organisation. */
				? sprintf( _n( 'The seats cannot be fewer than the %s person already in the organisation.', 'The seats cannot be fewer than the %s people already in the organisation.', $count, 'rooster-lms' ), number_format_i18n( $count ) )
				: __( 'Those seats are not valid.', 'rooster-lms' ),
			'invalid_kind' => __( 'That plan is of the other kind (organisation or individual).', 'rooster-lms' ),
			'invalid_plan' => __( 'That plan cannot be assigned (it is archived, or not an organisation plan).', 'rooster-lms' ),
			'invalid_assigned' => __( 'That plan is already assigned.', 'rooster-lms' ),
			'invalid_status' => __( 'That cannot be done in the plan\'s current status.', 'rooster-lms' ),
			'invalid_ends_at' => __( 'The end date must be a valid date in the future.', 'rooster-lms' ),
			'invalid_replaced' => __( 'Another plan is open now: change the plan instead of renewing this one.', 'rooster-lms' ),
			'invalid_assignment' => __( 'There is no plan to change: assign one first.', 'rooster-lms' ),
			'invalid_period_count' => __( 'The term must be between 1 and 36 periods.', 'rooster-lms' ),
			'invalid_price' => __( 'The price is not valid.', 'rooster-lms' ),
			'invalid_compare_price' => __( 'The earlier price must be a price above the display price (and the plan needs a display price).', 'rooster-lms' ),
			'invalid_offer_ends_at' => __( 'The offer\'s end is not a valid date and time.', 'rooster-lms' ),
			'invalid_badge_text' => __( 'The badge text can have at most 40 characters.', 'rooster-lms' ),
			'invalid_currency' => __( 'The currency must be a three-letter code such as EUR.', 'rooster-lms' ),
			'invalid_template' => __( 'Choose a master access template.', 'rooster-lms' ),
			'invalid_cta_url' => __( 'A link plan needs a valid web address.', 'rooster-lms' ),
			'invalid_cta' => __( 'That call to action needs Rooster LMS Pro.', 'rooster-lms' ),
			'invalid_course' => __( 'One of the courses does not exist.', 'rooster-lms' ),
			'invalid_category' => __( 'One of the categories is not a course category.', 'rooster-lms' ),
			'invalid_title' => __( 'The plan needs a name.', 'rooster-lms' ),
			'invalid_name' => __( 'The venue needs a name.', 'rooster-lms' ),
			'invalid_country' => __( 'The country must be a two-letter code such as GR.', 'rooster-lms' ),
			'invalid_map_url' => __( 'The map link must be a web address.', 'rooster-lms' ),
			'invalid_capacity' => __( 'The capacity is not valid.', 'rooster-lms' ),
			'invalid_timezone' => __( 'Choose a valid time zone.', 'rooster-lms' ),
			'invalid_location' => __( 'That organisation location does not exist.', 'rooster-lms' ),
			default => null,
		};
	}
}

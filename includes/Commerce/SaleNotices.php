<?php

namespace RoosterLMS\Commerce;

use RoosterLMS\Domain\Services;
use RoosterLMS\Messages\EventDispatcher;
use RoosterLMS\Messages\Side;
use RoosterLMS\Messages\StaffRoles;

defined( 'ABSPATH' ) || exit;

final class SaleNotices {

	public const ORG_PURCHASE = 'org_purchase';

	public const ORG_REFUND = 'org_refund';

	public static function register(): void {
		add_filter( 'rooster_lms_message_catalog', array( self::class, 'catalog' ) );
		add_action( 'rooster_lms_sale_changed', array( self::class, 'on_sale_changed' ), 30, 3 );
	}

	public static function catalog( $entries ) {
		if ( ! is_array( $entries ) ) {
			return $entries;
		}
		$common                        = array(
			'group'         => 'sales',
			'sides'         => array( Side::STAFF->value ),
			'staff_on'      => true,
			'staff_roles'   => StaffRoles::MANAGERS | StaffRoles::ADMINS,
			'staff_choices' => array( 'managers', 'unit_managers', 'admins' ),
			'timing'        => 0,
			'offset_min'    => 0,
			'placeholders'  => array( 'recipient', 'learner', 'organisation', 'plan', 'order', 'site', 'message' ),
			'subject'       => '',
			'body'          => '',
		);
		$entries[ self::ORG_PURCHASE ] = array_merge(
			$common,
			array(
				'label'         => __( 'An organisation bought a plan or seats', 'rooster-lms' ),
				'staff_label'   => __( 'An organisation bought a plan or seats', 'rooster-lms' ),
				'description'   => __( 'A purchase for an organisation (the organisation chosen at checkout): that organisation\'s managers, never another organisation\'s; the buyer is left out. A person\'s own purchase sends nothing here.', 'rooster-lms' ),
				'staff_subject' => __( '{{ organisation.name }} bought {{ plan.name }}', 'rooster-lms' ),
				'staff_body'    => __( '{{ learner.name | fallback: "Someone" }} bought {{ plan.name }} for {{ organisation.name }} (order {{ order.number | fallback: "-" }}).', 'rooster-lms' ),
			)
		);
		$entries[ self::ORG_REFUND ]   = array_merge(
			$common,
			array(
				'label'         => __( 'An organisation\'s purchase was refunded', 'rooster-lms' ),
				'staff_label'   => __( 'An organisation\'s purchase was refunded', 'rooster-lms' ),
				'description'   => __( 'A purchase for an organisation was refunded or cancelled, so its plan is cancelled and its seats end: that organisation\'s managers.', 'rooster-lms' ),
				'staff_subject' => __( 'Refunded: {{ plan.name }} of {{ organisation.name }}', 'rooster-lms' ),
				'staff_body'    => __( 'The order {{ order.number | fallback: "-" }} of {{ organisation.name }} for {{ plan.name }} was refunded or cancelled. The plan is cancelled: its seats and the courses it gave end.', 'rooster-lms' ),
			)
		);
		return $entries;
	}

	public static function on_sale_changed( $sale_id, $state = '', $flags = 0 ): int {
		unset( $flags );
		$state = (string) $state;
		if ( ! in_array( $state, array( 'granted', 'refunded', 'cancelled' ), true ) ) {
			return 0;
		}
		$sale = Services::sales()->get( (int) $sale_id );
		if ( null === $sale || $sale->assignment_id <= 0 ) {
			return 0;
		}
		$a = Services::plan_repo()->assignment( $sale->assignment_id );
		if ( null === $a || $a->org_id <= 0 ) {
			return 0;
		}
		$granted = 'granted' === $state;
		return EventDispatcher::staff_notice(
			$granted ? self::ORG_PURCHASE : self::ORG_REFUND,
			array(
				'org_id'        => $a->org_id,
				'user_id'       => $granted ? $sale->user_id : 0,
				'assignment_id' => $a->id,
				'order_id'      => $sale->order_id,
				'sale_id'       => $sale->id,
			)
		);
	}
}

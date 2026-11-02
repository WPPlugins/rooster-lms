<?php

namespace RoosterLMS\Earlier;

use RoosterLMS\Consent\OffersConsent;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;

defined( 'ABSPATH' ) || exit;

final class PrivacyExport {

	public const ID = 'rooster-lms-offer-emails';

	public static function add( $exporters ) {
		if ( ! is_array( $exporters ) ) {
			return $exporters;
		}
		$exporters[ self::ID ] = array(
			'exporter_friendly_name' => __( 'Rooster LMS: e-mail consent and offers', 'rooster-lms' ),
			'callback'               => array( self::class, 'export' ),
		);
		return $exporters;
	}

	public static function export( $email, $page = 1 ): array {
		$user = get_user_by( 'email', (string) $email );
		if ( ! $user instanceof \WP_User || (int) $page > 1 ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}
		$id    = (int) $user->ID;
		$group = array(
			'group_id'    => 'rooster-lms-offer-emails',
			'group_label' => __( 'Rooster LMS: e-mail consent and offers', 'rooster-lms' ),
		);
		$of    = Services::consent()->of( $id );
		$items = array(
			$group + array(
				'item_id' => 'rooster-lms-consent-now',
				'data'    => array(
					array(
						'name'  => __( 'E-mails about new related lessons', 'rooster-lms' ),
						'value' => match ( $of['offers'] ) {
							OffersConsent::YES => __( 'yes', 'rooster-lms' ),
							OffersConsent::NO => __( 'no', 'rooster-lms' ),
							OffersConsent::SOFT => __( 'soft opt-in at checkout', 'rooster-lms' ),
							default => __( 'not asked', 'rooster-lms' ),
						},
					),
					array(
						'name'  => __( 'Last answer', 'rooster-lms' ),
						'value' => ConsentProfile::last_line( $of['at'], $of['source'] ),
					),
				),
			),
		);
		foreach ( ConsentProfile::changes( $id ) as $n => $change ) {
			$items[] = $group + array(
				'item_id' => 'rooster-lms-consent-change-' . ( $n + 1 ),
				'data'    => array(
					array(
						'name'  => __( 'Consent change', 'rooster-lms' ),
						'value' => $change['text'],
					),
					array(
						'name'  => __( 'Date (UTC)', 'rooster-lms' ),
						'value' => $change['at'],
					),
				),
			);
		}
		foreach ( EarlierService::received( $id ) as $n => $notice ) {
			$items[] = $group + array(
				'item_id' => 'rooster-lms-offer-notice-' . ( $n + 1 ),
				'data'    => array(
					array(
						'name'  => __( 'E-mail about a new lesson or course', 'rooster-lms' ),
						'value' => EarlierService::target_title( $notice['course_id'], $notice['unit_id'] ) . ' (#' . $notice['course_id'] . ( $notice['unit_id'] > 0 ? '/' . $notice['unit_id'] : '' ) . ')',
					),
					array(
						'name'  => __( 'Date', 'rooster-lms' ),
						'value' => Format::date( $notice['at'] ),
					),
				),
			);
		}
		return array(
			'data' => $items,
			'done' => true,
		);
	}
}

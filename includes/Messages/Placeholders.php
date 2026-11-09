<?php

namespace RoosterLMS\Messages;

defined( 'ABSPATH' ) || exit;

final class Placeholders {

	public const HTML = array( 'message.details', 'invitation.rsvp_buttons', 'session.join_button' );

	private static ?array $memo = null;

	public static function catalogue(): array {
		if ( null !== self::$memo ) {
			return self::$memo;
		}
		$groups = array(
			'recipient'    => array(
				'label'  => __( 'Recipient', 'rooster-lms' ),
				'fields' => array(
					'first_name'    => __( 'First name', 'rooster-lms' ),
					'greeting_name' => __( 'First name as a greeting uses it (in Greek, the vocative)', 'rooster-lms' ),
					'last_name'     => __( 'Last name', 'rooster-lms' ),
					'name'          => __( 'Full name', 'rooster-lms' ),
				),
			),
			'learner'      => array(
				'label'  => __( 'Learner', 'rooster-lms' ),
				'fields' => array(
					'first_name'    => __( 'First name', 'rooster-lms' ),
					'last_name'     => __( 'Last name', 'rooster-lms' ),
					'name'          => __( 'Full name', 'rooster-lms' ),
					'email'         => __( 'E-mail address', 'rooster-lms' ),
					'manager_title' => __( 'What the manager of their unit is called (e.g. Department head)', 'rooster-lms' ),
				),
			),
			'course'       => array(
				'label'  => __( 'Course', 'rooster-lms' ),
				'fields' => array(
					'title' => __( 'Title', 'rooster-lms' ),
					'url'   => __( 'Link', 'rooster-lms' ),
				),
			),
			'lesson'       => array(
				'label'  => __( 'Lesson', 'rooster-lms' ),
				'fields' => array(
					'title' => __( 'Title', 'rooster-lms' ),
					'url'   => __( 'Link', 'rooster-lms' ),
				),
			),
			'session'      => array(
				'label'  => __( 'Live session', 'rooster-lms' ),
				'fields' => array(
					'when'        => __( 'Date and time (with the city of its time zone)', 'rooster-lms' ),
					'date'        => __( 'Date', 'rooster-lms' ),
					'time'        => __( 'Start time', 'rooster-lms' ),
					'end_time'    => __( 'End time', 'rooster-lms' ),
					'timezone'    => __( 'Time zone', 'rooster-lms' ),
					'duration'    => __( 'Duration in minutes', 'rooster-lms' ),
					'old_when'    => __( 'The old date and time (a lesson that moved)', 'rooster-lms' ),
					'join_url'    => __( 'Personal join link', 'rooster-lms' ),
					'join_button' => __( 'Join button', 'rooster-lms' ),
					'page_url'    => __( 'Lesson page link', 'rooster-lms' ),
				),
			),
			'venue'        => array(
				'label'  => __( 'Venue', 'rooster-lms' ),
				'fields' => array(
					'name'    => __( 'Name', 'rooster-lms' ),
					'address' => __( 'Address', 'rooster-lms' ),
					'city'    => __( 'City', 'rooster-lms' ),
					'map_url' => __( 'Map link', 'rooster-lms' ),
				),
			),
			'organisation' => array(
				'label'  => __( 'Organisation', 'rooster-lms' ),
				'fields' => array(
					'name'                 => __( 'Name', 'rooster-lms' ),
					'manager_title'        => __( 'What its managers are called (e.g. Group director)', 'rooster-lms' ),
					'manager_title_plural' => __( 'What its managers are called, plural (e.g. Group directors)', 'rooster-lms' ),
				),
			),
			'plan'         => array(
				'label'  => __( 'Plan', 'rooster-lms' ),
				'fields' => array(
					'name'    => __( 'Name', 'rooster-lms' ),
					'ends_on' => __( 'End date', 'rooster-lms' ),
					'status'  => __( 'Status', 'rooster-lms' ),
					'days'    => __( 'Days left', 'rooster-lms' ),
				),
			),
			'order'        => array(
				'label'  => _x( 'Order', 'WooCommerce order', 'rooster-lms' ),
				'fields' => array(
					'number' => __( 'Number', 'rooster-lms' ),
					'total'  => __( 'Total', 'rooster-lms' ),
					'url'    => __( 'Link', 'rooster-lms' ),
				),
			),
			'invitation'   => array(
				'label'  => __( 'Invitation', 'rooster-lms' ),
				'fields' => array(
					'title'        => __( 'Title', 'rooster-lms' ),
					'rsvp_buttons' => __( 'RSVP buttons (Yes / No)', 'rooster-lms' ),
					'rsvp_url'     => __( 'RSVP page link', 'rooster-lms' ),
				),
			),
			'site'         => array(
				'label'  => __( 'Site', 'rooster-lms' ),
				'fields' => array(
					'name'        => __( 'Site name', 'rooster-lms' ),
					'url'         => __( 'Site link', 'rooster-lms' ),
					'account_url' => __( 'Account page link', 'rooster-lms' ),
				),
			),
			'message'      => array(
				'label'  => __( 'Built-in content', 'rooster-lms' ),
				'fields' => array(
					'details' => __( 'The notice\'s details (course list, lesson, buttons)', 'rooster-lms' ),
					'subject' => __( 'The built-in subject', 'rooster-lms' ),
				),
			),
		);
		$filtered = apply_filters( 'rooster_lms_message_placeholders', $groups );
		$out      = array();
		foreach ( is_array( $filtered ) ? $filtered : $groups as $group => $def ) {
			if ( ! is_string( $group ) || 1 !== preg_match( '/^[a-z0-9_]+$/', $group ) || ! is_array( $def ) ) {
				continue;
			}
			$fields = array();
			foreach ( (array) ( $def['fields'] ?? array() ) as $field => $label ) {
				if ( is_string( $field ) && 1 === preg_match( '/^[a-z0-9_]+$/', $field ) ) {
					$fields[ $field ] = (string) $label;
				}
			}
			$out[ $group ] = array(
				'label'  => (string) ( $def['label'] ?? $group ),
				'fields' => $fields,
			);
		}
		self::$memo = $out;
		return $out;
	}

	public static function forget(): void {
		self::$memo = null;
	}

	public static function groups_for( string $key ): array {
		$entry = Catalog::entry( $key );
		$all   = array_keys( self::catalogue() );
		if ( null === $entry ) {
			return $all;
		}
		return array_values( array_intersect( $all, array_merge( (array) $entry['placeholders'], array( 'site' ) ) ) );
	}

	public static function is_html( string $name ): bool {
		return in_array( $name, (array) apply_filters( 'rooster_lms_message_html_placeholders', self::HTML ), true );
	}

	public static function is_url( string $name ): bool {
		return str_ends_with( $name, '_url' ) || str_ends_with( $name, '.url' );
	}

	public static function samples(): array {
		$start = \RoosterLMS\Core\Clock::timestamp() + DAY_IN_SECONDS;
		$zone  = wp_timezone();
		$home  = home_url( '/' );
		return array(
			'recipient.first_name'              => __( 'Maria', 'rooster-lms' ),
			'recipient.greeting_name'           => \RoosterLMS\I18n\Greeting::name( __( 'Maria', 'rooster-lms' ) ),
			'recipient.last_name'               => __( 'Papadopoulou', 'rooster-lms' ),
			'recipient.name'                    => __( 'Maria Papadopoulou', 'rooster-lms' ),
			'learner.first_name'                => __( 'Maria', 'rooster-lms' ),
			'learner.last_name'                 => __( 'Papadopoulou', 'rooster-lms' ),
			'learner.name'                      => __( 'Maria Papadopoulou', 'rooster-lms' ),
			'learner.email'                     => 'learner@example.com',
			'course.title'                      => __( 'Food safety basics', 'rooster-lms' ),
			'course.url'                        => $home,
			'lesson.title'                      => __( 'Hygiene in the kitchen', 'rooster-lms' ),
			'lesson.url'                        => $home,
			'session.when'                      => (string) wp_date( 'D j M, H:i', $start, $zone ) . ' (' . str_replace( '_', ' ', (string) wp_timezone_string() ) . ')',
			'session.date'                      => (string) wp_date( (string) get_option( 'date_format', 'j F Y' ), $start, $zone ),
			'session.time'                      => (string) wp_date( (string) get_option( 'time_format', 'H:i' ), $start, $zone ),
			'session.end_time'                  => (string) wp_date( (string) get_option( 'time_format', 'H:i' ), $start + HOUR_IN_SECONDS, $zone ),
			'session.timezone'                  => (string) wp_timezone_string(),
			'session.duration'                  => '60',
			'session.old_when'                  => (string) wp_date( 'D j M, H:i', $start - DAY_IN_SECONDS, $zone ),
			'session.join_url'                  => $home,
			'session.join_button'               => Context::button( __( 'Join the lesson', 'rooster-lms' ), $home ),
			'session.page_url'                  => $home,
			'venue.name'                        => __( 'Training centre', 'rooster-lms' ),
			'venue.address'                     => __( '1 Main Street', 'rooster-lms' ),
			'venue.city'                        => __( 'Athens', 'rooster-lms' ),
			'venue.map_url'                     => $home,
			'organisation.name'                 => __( 'Example Hotels', 'rooster-lms' ),
			'organisation.manager_title'        => __( 'Group director', 'rooster-lms' ),
			'organisation.manager_title_plural' => __( 'Group directors', 'rooster-lms' ),
			'learner.manager_title'             => __( 'Department head', 'rooster-lms' ),
			'plan.name'                         => __( 'Team plan', 'rooster-lms' ),
			'plan.ends_on'                      => (string) wp_date( (string) get_option( 'date_format', 'j F Y' ), $start + 6 * DAY_IN_SECONDS, $zone ),
			'plan.status'                       => \RoosterLMS\S1b\OrgPlan::status_label( \RoosterLMS\Plans\AssignmentStatus::GRACE ),
			'plan.days'                         => '7',
			'order.number'                      => '1234',
			'order.total'                       => '€90.00',
			'order.url'                         => $home,
			'invitation.title'                  => __( 'Hygiene in the kitchen', 'rooster-lms' ),
			'invitation.when'                   => (string) wp_date( (string) get_option( 'date_format', 'j F Y' ) . ' ' . (string) get_option( 'time_format', 'H:i' ), $start, $zone ),
			'invitation.rsvp_until'             => (string) wp_date( (string) get_option( 'date_format', 'j F Y' ), $start + DAY_IN_SECONDS, $zone ),
			'invitation.rsvp_url'               => $home,
			'invitation.rsvp_buttons'           => Context::button( __( 'Yes, I will be there', 'rooster-lms' ), $home ) . Context::button( __( 'No, I cannot attend', 'rooster-lms' ), $home, false ),
			'message.details'                   => '<ol style="font-family:Arial,Helvetica,sans-serif;margin:0 0 18px;padding-inline-start:22px;font-size:14px;line-height:1.5;"><li>' . esc_html__( 'Food safety basics', 'rooster-lms' ) . '</li></ol>',
			'message.subject'                   => __( 'Sample subject', 'rooster-lms' ),
		);
	}
}

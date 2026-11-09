<?php

namespace RoosterLMS\Messages;

use RoosterLMS\Blocks\LiveMarkup;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Domain\Services;
use RoosterLMS\Live\Lesson\Links;
use RoosterLMS\Live\Occurrence;
use RoosterLMS\Live\ProviderKey;
use RoosterLMS\Live\Session;

defined( 'ABSPATH' ) || exit;

final class Context {

	private array $memo = array();

	private ?array $live = null;

	public function __construct(
		public readonly int $recipient_id,
		public readonly string $lang,
		public readonly int $learner_id = 0,
		public readonly int $course_id = 0,
		public readonly int $unit_id = 0,
		public readonly int $occurrence_id = 0,
		public readonly int $org_id = 0,
		public readonly int $assignment_id = 0,
		public readonly int $order_id = 0,
		public readonly int $invitation_id = 0,
		public readonly array $values = array(),
		public readonly array $extra = array()
	) {}

	public function for_recipient( int $recipient_id, string $lang ): self {
		return new self( $recipient_id, $lang, $this->learner_id, $this->course_id, $this->unit_id, $this->occurrence_id, $this->org_id, $this->assignment_id, $this->order_id, $this->invitation_id, $this->values, $this->extra );
	}

	public function with_learner( int $learner_id ): self {
		return new self( $this->recipient_id, $this->lang, $learner_id, $this->course_id, $this->unit_id, $this->occurrence_id, $this->org_id, $this->assignment_id, $this->order_id, $this->invitation_id, $this->values, $this->extra );
	}

	public function with_values( array $values ): self {
		return new self( $this->recipient_id, $this->lang, $this->learner_id, $this->course_id, $this->unit_id, $this->occurrence_id, $this->org_id, $this->assignment_id, $this->order_id, $this->invitation_id, array_merge( $this->values, $values ), $this->extra );
	}

	public function resolver(): callable {
		return fn( string $name, array $params ): ?string => $this->value( $name, $params );
	}

	public function value( string $name, array $params = array() ): string {
		if ( array_key_exists( $name, $this->values ) ) {
			$value = (string) $this->values[ $name ];
		} else {
			list( $group, $field ) = array_pad( explode( '.', $name, 2 ), 2, '' );
			if ( str_starts_with( $field, 'manager_title' ) && in_array( $group, array( 'learner', 'organisation' ), true ) ) {
				$group = 'managers:' . $group;
			}
			if ( ! array_key_exists( $group, $this->memo ) ) {
				$this->memo[ $group ] = $this->group( $group );
			}
			$value = (string) ( $this->memo[ $group ][ $field ] ?? '' );
		}
		return (string) apply_filters( 'rooster_lms_message_placeholder_value', $value, $name, $this, $params );
	}

	private function group( string $group ): array {
		switch ( $group ) {
			case 'recipient':
				$person = self::person( $this->recipient_id, false );
				$first                   = array_key_exists( 'recipient.first_name', $this->values ) ? (string) $this->values['recipient.first_name'] : (string) ( get_userdata( $this->recipient_id )->first_name ?? '' );
				$person['greeting_name'] = \RoosterLMS\I18n\Greeting::name( $first, '' !== $this->lang ? $this->lang : (string) get_locale() );
				return $person;
			case 'learner':
				return self::person( $this->learner_id > 0 ? $this->learner_id : $this->recipient_id, true );
			case 'course':
				return $this->course();
			case 'lesson':
				return $this->lesson();
			case 'session':
				return $this->session();
			case 'venue':
				return $this->venue();
			case 'organisation':
				return $this->organisation();
			case 'managers:organisation':
				return $this->org_managers();
			case 'managers:learner':
				return $this->learner_manager();
			case 'plan':
				return $this->plan();
			case 'order':
				return $this->order();
			case 'site':
				return array(
					'name'        => wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
					'url'         => home_url( '/' ),
					'account_url' => \RoosterLMS\Account\AccountUrls::has_page() ? \RoosterLMS\Account\AccountUrls::url( 'settings', 'learner' ) : wp_login_url(),
				);
			default:
				return array();
		}
	}

	private static function person( int $user_id, bool $email ): array {
		$user = $user_id > 0 ? get_userdata( $user_id ) : false;
		if ( ! $user instanceof \WP_User ) {
			return array();
		}
		$first = '' !== (string) $user->first_name ? (string) $user->first_name : (string) $user->display_name;
		$out   = array(
			'first_name' => $first,
			'last_name'  => (string) $user->last_name,
			'name'       => trim( (string) $user->first_name . ' ' . (string) $user->last_name ) !== '' ? trim( (string) $user->first_name . ' ' . (string) $user->last_name ) : (string) $user->display_name,
		);
		if ( $email ) {
			$out['email'] = (string) $user->user_email;
		}
		return $out;
	}

	private function course(): array {
		$course_id = $this->course_id > 0 ? $this->course_id : (int) ( $this->live()[0]?->course_id ?? 0 );
		if ( $course_id <= 0 ) {
			return array();
		}
		$titles = Services::posts()->titles( ObjectType::COURSE, array( $course_id ), $this->lang );
		return array(
			'title' => (string) ( $titles[ $course_id ]['title'] ?? '' ),
			'url'   => \RoosterLMS\Routing\Urls::course_url( $course_id, $this->lang ),
		);
	}

	private function lesson(): array {
		list( $s ) = $this->live();
		if ( null !== $s ) {
			return array(
				'title' => Services::live_session_repo()->title( $s, $this->lang ),
				'url'   => Links::session( $s ),
			);
		}
		if ( $this->unit_id <= 0 ) {
			return array();
		}
		$titles = Services::posts()->titles( ObjectType::UNIT, array( $this->unit_id ), $this->lang );
		return array(
			'title' => (string) ( $titles[ $this->unit_id ]['title'] ?? '' ),
			'url'   => Links::unit( $this->unit_id, $this->course_id ),
		);
	}

	private function live(): array {
		if ( null === $this->live ) {
			$o          = $this->occurrence_id > 0 ? Services::live_session_repo()->occurrence( $this->occurrence_id ) : null;
			$s          = null === $o ? null : Services::live_session_repo()->get( $o->session_id );
			$this->live = array( $s, $o );
		}
		return $this->live;
	}

	private function zone( string $session_zone ): \DateTimeZone {
		$zone = '' !== $session_zone && \RoosterLMS\Live\Schedule::is_zone( $session_zone ) ? $session_zone : (string) wp_timezone_string();
		$zone = (string) apply_filters( 'rooster_lms_recipient_timezone', $zone, $this->recipient_id );
		try {
			return new \DateTimeZone( '' !== $zone ? $zone : 'UTC' );
		} catch ( \Exception $e ) {
			unset( $e );
			return wp_timezone();
		}
	}

	private function session(): array {
		list( $s, $o ) = $this->live();
		if ( null === $s || null === $o ) {
			return array();
		}
		$zone  = $this->zone( $s->timezone );
		$start = $o->start()->getTimestamp();
		$end   = ( new \DateTimeImmutable( $o->ends_at, new \DateTimeZone( 'UTC' ) ) )->getTimestamp();
		$tf    = (string) get_option( 'time_format', 'H:i' );
		$out   = array(
			'when'     => self::when( $start, $zone ),
			'date'     => (string) wp_date( (string) get_option( 'date_format', 'j F Y' ), $start, $zone ),
			'time'     => (string) wp_date( $tf, $start, $zone ),
			'end_time' => (string) wp_date( $tf, $end, $zone ),
			'timezone' => $zone->getName(),
			'duration' => (string) max( 0, (int) round( ( $end - $start ) / MINUTE_IN_SECONDS ) ),
			'page_url' => Links::session( $s ),
			'old_when' => '',
		);
		$old   = (string) ( $this->extra['old_start'] ?? '' );
		if ( 1 === preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $old ) ) {
			$out['old_when'] = self::when( ( new \DateTimeImmutable( $old, new \DateTimeZone( 'UTC' ) ) )->getTimestamp(), $zone );
		}
		if ( $this->recipient_id > 0 && ! in_array( $s->provider, array( ProviderKey::IN_PERSON, ProviderKey::STREAM ), true ) ) {
			$out['join_url']    = Links::personal_join( $this->recipient_id, $s->id );
			$out['join_button'] = self::button( __( 'Join the lesson', 'rooster-lms' ), $out['join_url'] );
		}
		return $out;
	}

	public static function when( int $ts, \DateTimeZone $zone ): string {
		$same = wp_date( 'Y', $ts, $zone ) === wp_date( 'Y', \RoosterLMS\Core\Clock::timestamp(), $zone );
		/* translators: PHP date format of a live session's day, e.g. "Tue 14 Oct". */
		$day = (string) wp_date( $same ? __( 'D j M', 'rooster-lms' ) : __( 'D j M Y', 'rooster-lms' ), $ts, $zone );
		return sprintf(
			/* translators: 1: day (e.g. "Tue 14 Oct"), 2: time, 3: city of the meeting's time zone. */
			__( '%1$s, %2$s (%3$s)', 'rooster-lms' ),
			$day,
			(string) wp_date( (string) get_option( 'time_format', 'H:i' ), $ts, $zone ),
			LiveMarkup::city( $zone->getName() )
		);
	}

	private function venue(): array {
		list( $s ) = $this->live();
		$venue_id  = null === $s ? 0 : $s->venue_id;
		$course_id = null === $s ? $this->course_id : $s->course_id;
		if ( $venue_id <= 0 && $course_id > 0 && ( null === $s || \RoosterLMS\Content\Delivery::ONLINE !== $s->delivery ) ) {
			$venue_id = (int) ( Services::course_repo()->get( $course_id )?->venue_id ?? 0 );
		}
		$venue = $venue_id > 0 ? Services::venue_repo()->get( $venue_id ) : null;
		if ( null === $venue ) {
			return array();
		}
		$names = Services::venue_repo()->names( array( $venue->id ), $this->lang )[ $venue->id ] ?? array();
		return array(
			'name'    => (string) ( $names['name'] ?? $venue->name ),
			'address' => (string) ( $names['address'] ?? $venue->address ),
			'city'    => (string) $venue->city,
			'map_url' => (string) $venue->map_url,
		);
	}

	private function organisation(): array {
		$org_id = $this->org_id;
		if ( $org_id <= 0 && $this->assignment_id > 0 ) {
			$org_id = (int) ( Services::plan_repo()->assignment( $this->assignment_id )?->org_id ?? 0 );
		}
		$org = $org_id > 0 ? Services::org_repo()->get( $org_id ) : null;
		return null === $org ? array() : array( 'name' => \RoosterLMS\Orgs\OrgBranding::of( $org, $this->lang, $this->learner_id > 0 ? $this->learner_id : $this->recipient_id )->name );
	}

	private function org_managers(): array {
		$org_id = $this->org_id;
		if ( $org_id <= 0 && $this->assignment_id > 0 ) {
			$org_id = (int) ( Services::plan_repo()->assignment( $this->assignment_id )?->org_id ?? 0 );
		}
		$org = $org_id > 0 ? Services::org_repo()->get( $org_id ) : null;
		if ( null === $org ) {
			return array();
		}
		$unit  = \RoosterLMS\Orgs\ApparentRoot::unit_in( $org->id );
		$title = $unit > 0 && \RoosterLMS\Orgs\ApparentRoot::passes_through( $this->learner_id > 0 ? $this->learner_id : $this->recipient_id, $org->id )
			? \RoosterLMS\Orgs\ManagerTitles::for_unit( $unit, $this->lang )
			: \RoosterLMS\Orgs\ManagerTitles::for_org( $org, $this->lang );
		return array(
			'manager_title'        => \RoosterLMS\I18n\Words::in_sentence( (string) $title['singular'] ),
			'manager_title_plural' => \RoosterLMS\I18n\Words::in_sentence( (string) $title['plural'] ),
		);
	}

	private function learner_manager(): array {
		$user = $this->learner_id > 0 ? $this->learner_id : $this->recipient_id;
		$org  = $this->org_id > 0 && $user > 0 ? Services::org_repo()->get( $this->org_id ) : null;
		if ( null === $org ) {
			return array();
		}
		$member = Services::member_repo()->get( $org->id, $user );
		$title  = null !== $member && $member->location_id > 0 ? \RoosterLMS\Orgs\ManagerTitles::for_unit( $member->location_id, $this->lang ) : \RoosterLMS\Orgs\ManagerTitles::for_org( $org, $this->lang );
		return array( 'manager_title' => \RoosterLMS\I18n\Words::in_sentence( (string) $title['singular'] ) );
	}

	private function plan(): array {
		$a = $this->assignment_id > 0 ? Services::plan_repo()->assignment( $this->assignment_id ) : null;
		if ( null === $a ) {
			return array();
		}
		$ends = null === $a->ends_at ? 0 : ( new \DateTimeImmutable( (string) $a->ends_at, new \DateTimeZone( 'UTC' ) ) )->getTimestamp();
		$status = \RoosterLMS\Plans\AssignmentStatus::from_slug( (string) ( $this->extra['status'] ?? '' ) ) ?? $a->status;
		return array(
			'name'    => (string) ( \RoosterLMS\S1b\OrgPlan::titles( array( $a->plan_id ), $this->lang )[ $a->plan_id ] ?? '' ),
			'ends_on' => $ends > 0 ? \RoosterLMS\I18n\Format::date( (string) $a->ends_at ) : '',
			'status'  => \RoosterLMS\S1b\OrgPlan::status_label( $status ),
			'days'    => $ends > 0 ? (string) max( 0, (int) ceil( ( $ends - \RoosterLMS\Core\Clock::timestamp() ) / DAY_IN_SECONDS ) ) : '',
		);
	}

	private function order(): array {
		if ( $this->order_id <= 0 || ! function_exists( 'wc_get_order' ) ) {
			return array();
		}
		$order = wc_get_order( $this->order_id );
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_order_number' ) ) {
			return array();
		}
		return array(
			'number' => (string) $order->get_order_number(),
			'total'  => function_exists( 'wc_price' ) ? html_entity_decode( wp_strip_all_tags( (string) wc_price( (float) $order->get_total() ) ), ENT_QUOTES, 'UTF-8' ) : (string) $order->get_total(),
			'url'    => method_exists( $order, 'get_view_order_url' ) ? (string) $order->get_view_order_url() : '',
		);
	}

	public static function button( string $label, string $url, bool $primary = true ): string {
		$style = $primary
			? 'display:inline-block;padding:10px 18px;background:#2a69b8;color:#ffffff;text-decoration:none;border-radius:6px;font-size:15px;'
			: 'display:inline-block;padding:9px 17px;border:1px solid #2a69b8;color:#2a69b8;text-decoration:none;border-radius:6px;font-size:15px;';
		return '<p style="margin:16px 0;"><a href="' . esc_url( $url ) . '" style="font-family:Arial,Helvetica,sans-serif;' . $style . '">' . esc_html( $label ) . '</a></p>';
	}
}

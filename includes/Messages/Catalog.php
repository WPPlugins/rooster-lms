<?php

namespace RoosterLMS\Messages;

use RoosterLMS\I18n\Language;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Notify\NotificationKey;

defined( 'ABSPATH' ) || exit;

final class Catalog {

	public const GROUPS = array( 'courses', 'live', 'plans', 'sales', 'admissions', 'registration', 'invitations', 'custom' );

	private static array $memo = array();

	public static function group_labels(): array {
		return array(
			'courses'      => __( 'Courses and enrolment', 'rooster-lms' ),
			'live'         => __( 'Live lessons', 'rooster-lms' ),
			'plans'        => __( 'Plans', 'rooster-lms' ),
			'sales'        => __( 'Sales', 'rooster-lms' ),
			'admissions'   => __( 'Admissions', 'rooster-lms' ),
			'registration' => __( 'Registration and account', 'rooster-lms' ),
			'invitations'  => __( 'Invitations', 'rooster-lms' ),
			'custom'       => __( 'Custom', 'rooster-lms' ),
		);
	}

	public static function entries(): array {
		$locale = (string) get_locale();
		if ( isset( self::$memo[ $locale ] ) ) {
			return self::$memo[ $locale ];
		}
		$both    = array( Side::LEARNER->value, Side::STAFF->value );
		$learner = array( Side::LEARNER->value );
		$staff   = array( Side::STAFF->value );
		$live    = array( 'recipient', 'learner', 'course', 'lesson', 'session', 'venue', 'site', 'message' );
		$course  = array( 'recipient', 'learner', 'course', 'organisation', 'site', 'message' );
		$entries = array();
		foreach ( NotificationKey::cases() as $key ) {
			$entry = array(
				'group'        => 'courses',
				'label'        => $key->label(),
				'staff_label'  => '',
				'sides'        => $learner,
				'staff_on'     => false,
				'staff_roles'  => 0,
				'timing'       => Timing::ON_EVENT->value,
				'offset_min'   => 0,
				'placeholders' => $course,
				'description'  => '',
			);
			switch ( $key ) {
				case NotificationKey::WELCOME:
					$entry['group']       = 'registration';
					$entry['description'] = __( 'A new learner gets the list of their courses.', 'rooster-lms' );
					break;
				case NotificationKey::JOB_ROLE_CHANGED:
					$entry['group']       = 'registration';
					$entry['description'] = __( 'A learner\'s job role changed, with the courses it adds.', 'rooster-lms' );
					break;
				case NotificationKey::PROGRAMME_CHANGED:
					$entry['description'] = __( 'Courses were added to a learner\'s training programme (one digest).', 'rooster-lms' );
					break;
				case NotificationKey::ENROLLED_BULK:
				case NotificationKey::UNENROLLED_BULK:
					$entry['description'] = __( 'One e-mail per learner after a bulk enrolment or removal.', 'rooster-lms' );
					break;
				case NotificationKey::QUIZ_REGRADED:
					$entry['description'] = __( 'Sent only when a regrade run asks for it.', 'rooster-lms' );
					break;
				case NotificationKey::RESULTS_RELEASED:
					$entry['description'] = __( 'Withheld exam results were published.', 'rooster-lms' );
					break;
				case NotificationKey::ANNOUNCEMENT:
					$entry['description'] = __( 'Instructors and managers may also send their announcements by e-mail.', 'rooster-lms' );
					break;
				case NotificationKey::PLAN_EXPIRING:
				case NotificationKey::PLAN_STATUS:
					$entry['group']        = 'plans';
					$entry['sides']        = $both;
					$entry['staff_roles']  = StaffRoles::ADMINS;
					$entry['placeholders'] = array( 'recipient', 'organisation', 'plan', 'site', 'message' );
					$entry['staff_label']  = NotificationKey::PLAN_EXPIRING === $key ? __( 'A plan ends soon (staff copy)', 'rooster-lms' ) : __( 'A plan ended (staff copy)', 'rooster-lms' );
					$entry['description']  = __( 'The plan\'s managers or its holder; staff can get a copy.', 'rooster-lms' );
					break;
				case NotificationKey::LIVE_REMINDER_24H:
				case NotificationKey::LIVE_REMINDER_1H:
					$entry['group']        = 'live';
					$entry['sides']        = $both;
					$entry['staff_roles']  = StaffRoles::TRAINERS;
					$entry['timing']       = Timing::BEFORE->value;
					$entry['offset_min']   = NotificationKey::LIVE_REMINDER_24H === $key ? 1440 : 60;
					$entry['placeholders'] = $live;
					$entry['staff_label']  = NotificationKey::LIVE_REMINDER_24H === $key ? __( 'Your lesson is tomorrow (trainers)', 'rooster-lms' ) : __( 'Your lesson starts in one hour (trainers)', 'rooster-lms' );
					$entry['description']  = __( 'A reminder before a booked live lesson; each learner can switch reminders off.', 'rooster-lms' );
					break;
				case NotificationKey::LIVE_CHANGED:
				case NotificationKey::LIVE_CANCELLED:
				case NotificationKey::RECORDING_AVAILABLE:
					$entry['group']        = 'live';
					$entry['sides']        = $both;
					$entry['staff_roles']  = StaffRoles::TRAINERS;
					$entry['placeholders'] = $live;
					$entry['staff_label']  = match ( $key ) {
						NotificationKey::LIVE_CHANGED => __( 'Lesson moved (trainers)', 'rooster-lms' ),
						NotificationKey::LIVE_CANCELLED => __( 'Lesson cancelled (trainers)', 'rooster-lms' ),
						default => __( 'Recording available (trainers)', 'rooster-lms' ),
					};
					break;
				case NotificationKey::EARLIER_LEARNERS:
					$entry['group']        = 'invitations';
					$entry['placeholders'] = array( 'recipient', 'course', 'lesson', 'site', 'message' );
					$entry['description']  = __( '"Tell earlier learners": consenting earlier learners only, with the one-click unsubscribe.', 'rooster-lms' );
					break;
				case NotificationKey::PLACEMENT_CHANGED:
				case NotificationKey::PROMOTION_COMPLETED:
					$entry['sides']       = $both;
					$entry['staff_roles'] = StaffRoles::ADMINS;
					$entry['staff_label'] = NotificationKey::PLACEMENT_CHANGED === $key ? __( 'A learner\'s placement changed (staff copy)', 'rooster-lms' ) : __( 'A promotion was completed (staff copy)', 'rooster-lms' );
					$entry['description'] = __( 'Sent when the Enterprise add-on places learners or completes a promotion.', 'rooster-lms' );
					break;
				case NotificationKey::STAFF_ENROLLED:
				case NotificationKey::STAFF_COMPLETED:
					$entry['sides'] = $staff;
					$entry['staff_on']     = false;
					$entry['staff_roles']  = StaffRoles::TRAINERS;
					$entry['staff_label']  = $key->label();
					$entry['placeholders'] = array( 'recipient', 'course', 'site', 'message' );
					$entry['description']  = __( 'One digest per trainer, a few minutes after the first change.', 'rooster-lms' );
					break;
				case NotificationKey::STAFF_TO_GRADE:
					$entry['sides']         = $staff;
					$entry['staff_on']      = true;
					$entry['staff_roles']   = StaffRoles::TRAINERS | StaffRoles::ADMINS;
					$entry['staff_choices'] = array( 'trainers', 'admins' );
					$entry['staff_label']   = $key->label();
					$entry['placeholders']  = array( 'recipient', 'course', 'site', 'message' );
					$entry['description']   = __( 'Assignments handed in and quiz essays waiting for a grade: one digest per grader, with a link to each try.', 'rooster-lms' );
					break;
				case NotificationKey::QUIZ_REPORT_NEW:
					$entry['sides']         = $staff;
					$entry['staff_on']      = true;
					$entry['staff_roles']   = StaffRoles::TRAINERS | StaffRoles::ADMINS;
					$entry['staff_choices'] = array( 'trainers', 'admins' );
					$entry['staff_label']   = $key->label();
					$entry['placeholders']  = array( 'recipient', 'course', 'site', 'message' );
					$entry['description']   = __( 'A learner reported a problem with a quiz attempt: one message per grader, with a link to each report.', 'rooster-lms' );
					break;
				case NotificationKey::QUIZ_REPORT_ANSWERED:
					$entry['placeholders'] = array( 'recipient', 'course', 'site', 'message' );
					$entry['description']  = __( 'Staff answered a problem the learner reported with a quiz, or corrected the answer.', 'rooster-lms' );
					break;
				case NotificationKey::ENROL_REQUEST_NEW:
					$entry['sides']         = $staff;
					$entry['staff_on']      = true;
					$entry['staff_roles']   = StaffRoles::TRAINERS | StaffRoles::MANAGERS | StaffRoles::ADMINS;
					$entry['staff_choices'] = array( 'trainers', 'managers', 'admins' );
					$entry['staff_label']   = $key->label();
					$entry['placeholders']  = array( 'recipient', 'course', 'site', 'message' );
					$entry['description']   = __( 'A learner asked to join a course whose enrolment is on approval: one message per person who may approve it, with a link to the requests.', 'rooster-lms' );
					break;
				case NotificationKey::ENROL_REQUEST_DECIDED:
					$entry['placeholders'] = array( 'recipient', 'course', 'site', 'message' );
					$entry['description']  = __( 'A request to join a course was approved or not accepted, with the note staff wrote.', 'rooster-lms' );
					break;
				default:
					break;
			}
			$entries[ $key->value ] = $entry;
		}
		$filtered = apply_filters( 'rooster_lms_message_catalog', $entries );
		$out      = array();
		foreach ( is_array( $filtered ) ? $filtered : $entries as $key => $entry ) {
			if ( ! is_string( $key ) || '' === $key || Template::CUSTOM === $key || strlen( $key ) > 64 || ! is_array( $entry ) ) {
				continue;
			}
			$entry['group']        = in_array( $entry['group'] ?? '', self::GROUPS, true ) ? $entry['group'] : 'courses';
			$entry['sides']        = array_values( array_intersect( array( 1, 2 ), array_map( 'intval', (array) ( $entry['sides'] ?? array( 1 ) ) ) ) );
			$entry['placeholders'] = array_values( array_map( 'strval', (array) ( $entry['placeholders'] ?? array( 'recipient', 'site' ) ) ) );
			$entry['label']        = (string) ( $entry['label'] ?? $key );
			$entry['staff_label']  = (string) ( $entry['staff_label'] ?? '' );
			$entry['staff_on']     = (bool) ( $entry['staff_on'] ?? false );
			$entry['staff_roles']  = (int) ( $entry['staff_roles'] ?? StaffRoles::ADMINS );
			$entry['timing']       = (int) ( $entry['timing'] ?? 0 );
			$entry['offset_min']   = (int) ( $entry['offset_min'] ?? 0 );
			$entry['description']  = (string) ( $entry['description'] ?? '' );
			$entry['staff_choices'] = array_values( array_intersect( array_keys( StaffRoles::bits() ), array_map( 'strval', (array) ( $entry['staff_choices'] ?? array() ) ) ) );
			$out[ $key ]            = $entry;
		}
		self::$memo[ $locale ] = $out;
		return $out;
	}

	public static function entry( string $key ): ?array {
		return self::entries()[ $key ] ?? null;
	}

	public static function forget(): void {
		self::$memo = array();
	}

	public static function label( string $key, Side $side ): string {
		$entry = self::entry( $key );
		if ( null === $entry ) {
			return $key;
		}
		return Side::STAFF === $side && '' !== $entry['staff_label'] ? $entry['staff_label'] : $entry['label'];
	}

	public static function events(): array {
		return array(
			'course_enrolled'     => __( 'A learner is enrolled in a course', 'rooster-lms' ),
			'lesson_completed'    => __( 'A learner completes a lesson', 'rooster-lms' ),
			'course_completed'    => __( 'A learner completes a course', 'rooster-lms' ),
			'quiz_failed'         => __( 'A learner fails a quiz', 'rooster-lms' ),
			'quiz_passed'         => __( 'A learner passes a quiz', 'rooster-lms' ),
			'certificate_issued'  => __( 'A certificate is issued', 'rooster-lms' ),
			'attendance_certificate_issued' => __( 'A certificate of attendance is issued', 'rooster-lms' ),
			'learner_inactive'    => __( 'A learner has been inactive for a while', 'rooster-lms' ),
			'cohort_starts'       => __( 'A cohort starts', 'rooster-lms' ),
			'live_scheduled'      => __( 'A live lesson is scheduled', 'rooster-lms' ),
			'live_changed'        => __( 'A live lesson moves', 'rooster-lms' ),
			'live_cancelled'      => __( 'A live lesson is cancelled', 'rooster-lms' ),
			'live_started'        => __( 'A live lesson starts', 'rooster-lms' ),
			'live_recorded'       => __( 'A live lesson\'s recording is ready', 'rooster-lms' ),
			'invitation_sent'     => __( 'An invitation is sent', 'rooster-lms' ),
			'rsvp_yes'            => __( 'An invited person answers yes', 'rooster-lms' ),
			'rsvp_no'             => __( 'An invited person answers no', 'rooster-lms' ),
			'plan_assigned'       => __( 'A plan is assigned', 'rooster-lms' ),
			'plan_lapsed'         => __( 'A plan lapses', 'rooster-lms' ),
			'unit_changed'        => __( 'A part of an organisation\'s structure changes', 'rooster-lms' ),
			'role_assigned'       => __( 'Someone is given authority over part of an organisation', 'rooster-lms' ),
			'offering_opened'     => __( 'A run of a course opens for an organisation', 'rooster-lms' ),
			'offering_closed'     => __( 'A run of a course closes', 'rooster-lms' ),
			'cohort_joined'       => __( 'A learner joins a cohort', 'rooster-lms' ),
			'member_joined'       => __( 'Someone joins an organisation', 'rooster-lms' ),
			'placement_changed'   => __( 'A learner gets a new placement', 'rooster-lms' ),
			'promotion_completed' => __( 'A promotion to the next year is completed', 'rooster-lms' ),
			'invitation_attended' => __( 'An invited person attends', 'rooster-lms' ),
			'invitation_enrolled' => __( 'An invited person enrols', 'rooster-lms' ),
			'invitation_joined'   => __( 'An invited person joins the cohort', 'rooster-lms' ),
		);
	}

	public static function default_text( string $key, Side $side ): array {
		$hello  = self::greeting();
		$closer = '<p>{{ site.name }}</p>';
		if ( Side::STAFF === $side ) {
			$text = self::staff_text( $key );
		} else {
			$text = match ( $key ) {
				'welcome' => array( __( 'Welcome to {{ site.name }}: your courses', 'rooster-lms' ), __( 'You have been registered on {{ site.name }}. Below are the courses assigned to you, in the order we recommend you follow them.', 'rooster-lms' ) ),
				'programme_changed' => array( __( 'New in your training programme', 'rooster-lms' ), __( 'New courses have been added to your training programme:', 'rooster-lms' ) ),
				'job_role_changed' => array( __( 'Your job role has changed', 'rooster-lms' ), __( 'Your job role has changed. These courses are new in your training programme:', 'rooster-lms' ) ),
				'enrolled_bulk' => array( __( 'You have been enrolled in new courses', 'rooster-lms' ), __( 'You now have access to:', 'rooster-lms' ) ),
				'unenrolled_bulk' => array( __( 'You have been removed from courses', 'rooster-lms' ), __( 'You no longer have access to:', 'rooster-lms' ) ),
				'quiz_regraded' => array( __( 'Your quiz result has been updated', 'rooster-lms' ), __( 'The answer key of a quiz you took was corrected, and your result was recalculated:', 'rooster-lms' ) ),
				'results_released' => array( __( 'Your exam results have been published', 'rooster-lms' ), __( 'The results of an exam you took have been published:', 'rooster-lms' ) ),
				'announcement' => array( __( 'New announcements', 'rooster-lms' ), __( 'There are announcements for you:', 'rooster-lms' ) ),
				'plan_expiring' => array( __( 'Your plan “{{ plan.name }}” ends soon', 'rooster-lms' ), __( 'Your plan is ending soon. Renew it to keep your courses without a break.', 'rooster-lms' ) ),
				'plan_status' => array( __( 'Your plan “{{ plan.name }}” has ended', 'rooster-lms' ), __( 'The plan has ended. Access continues for a short grace period; renew the plan to keep it.', 'rooster-lms' ) ),
				'live_reminder_24h' => array( __( 'Tomorrow: {{ lesson.title }}', 'rooster-lms' ), __( 'Your live lesson {{ lesson.title }} starts on {{ session.when }}.', 'rooster-lms' ) ),
				'live_reminder_1h' => array( __( 'Starting soon: {{ lesson.title }}', 'rooster-lms' ), __( 'Your live lesson {{ lesson.title }} starts in one hour ({{ session.when }}).', 'rooster-lms' ) ),
				'live_changed' => array( __( 'New time: {{ lesson.title }}', 'rooster-lms' ), __( 'The live lesson {{ lesson.title }} has moved from {{ session.old_when }} to {{ session.when }}. The calendar file attached updates your calendar.', 'rooster-lms' ) ),
				'live_cancelled' => array( __( 'Cancelled: {{ lesson.title }}', 'rooster-lms' ), __( 'The live lesson {{ lesson.title }} on {{ session.when }} has been cancelled.', 'rooster-lms' ) ),
				'recording_available' => array( __( 'Recording available: {{ lesson.title }}', 'rooster-lms' ), __( 'The recording of the live lesson {{ lesson.title }} is ready to watch.', 'rooster-lms' ) ),
				'earlier_learners' => array( __( 'A new lesson related to yours: {{ lesson.title }}', 'rooster-lms' ), __( 'A new lesson related to one you attended is open for booking.', 'rooster-lms' ) ),
				'placement_changed' => array( __( 'Your placement has changed', 'rooster-lms' ), __( 'You have a new placement. These are your courses now:', 'rooster-lms' ) ),
				'promotion_completed' => array( __( 'You have moved up', 'rooster-lms' ), __( 'Your new school year has started. These are your courses now:', 'rooster-lms' ) ),
				'quiz_report_answered' => array( __( 'Your problem report was answered', 'rooster-lms' ), __( 'Staff have answered the problem you reported with a quiz:', 'rooster-lms' ) ),
				'enrol_request_decided' => array( __( 'Your request to join a course was answered', 'rooster-lms' ), __( 'Thank you for your interest. Here is the answer to your request:', 'rooster-lms' ) ),
				default => self::filtered_text( $key, false ),
			};
		}
		if ( '' === $text[0] && '' === $text[1] ) {
			return array(
				'subject' => '',
				'body'    => '',
			);
		}
		return array(
			'subject' => $text[0],
			'body'    => $hello . '<p>' . $text[1] . '</p>{{ message.details }}' . $closer,
		);
	}

	private static function staff_text( string $key ): array {
		return match ( $key ) {
			'live_reminder_24h' => array( __( 'Your lesson tomorrow: {{ lesson.title }}', 'rooster-lms' ), __( 'You teach the live lesson {{ lesson.title }} on {{ session.when }}.', 'rooster-lms' ) ),
			'live_reminder_1h' => array( __( 'Your lesson starts in one hour: {{ lesson.title }}', 'rooster-lms' ), __( 'You teach the live lesson {{ lesson.title }} in one hour ({{ session.when }}).', 'rooster-lms' ) ),
			'live_changed' => array( __( 'Lesson moved: {{ lesson.title }}', 'rooster-lms' ), __( 'The live lesson {{ lesson.title }} has moved from {{ session.old_when }} to {{ session.when }}.', 'rooster-lms' ) ),
			'live_cancelled' => array( __( 'Lesson cancelled: {{ lesson.title }}', 'rooster-lms' ), __( 'The live lesson {{ lesson.title }} on {{ session.when }} has been cancelled.', 'rooster-lms' ) ),
			'recording_available' => array( __( 'Recording attached: {{ lesson.title }}', 'rooster-lms' ), __( 'A recording was attached to the live lesson {{ lesson.title }}; its learners are told.', 'rooster-lms' ) ),
			'plan_expiring' => array( __( 'A plan ends soon: {{ plan.name }}', 'rooster-lms' ), __( 'The plan {{ plan.name }} of {{ organisation.name | fallback: "a learner" }} ends on {{ plan.ends_on }}.', 'rooster-lms' ) ),
			'plan_status' => array( __( 'A plan ended: {{ plan.name }}', 'rooster-lms' ), __( 'The plan {{ plan.name }} of {{ organisation.name | fallback: "a learner" }} is now: {{ plan.status }}.', 'rooster-lms' ) ),
			'staff_enrolled' => array( __( 'New learners in your courses', 'rooster-lms' ), __( 'Learners have been enrolled in courses you teach:', 'rooster-lms' ) ),
			'staff_completed' => array( __( 'Learners completed your courses', 'rooster-lms' ), __( 'Learners have completed courses you teach:', 'rooster-lms' ) ),
			'staff_to_grade' => array( __( 'Work waiting for a grade', 'rooster-lms' ), __( 'Learners have handed in work for you to grade:', 'rooster-lms' ) ),
			'quiz_report_new' => array( __( 'A learner reported a problem with a quiz', 'rooster-lms' ), __( 'Learners reported problems with quiz attempts you may grade:', 'rooster-lms' ) ),
			'enrol_request_new' => array( __( 'A learner asked to join a course', 'rooster-lms' ), __( 'Learners have asked to join courses whose enrolment you approve:', 'rooster-lms' ) ),
			'placement_changed' => array( __( 'A learner\'s placement changed', 'rooster-lms' ), __( '{{ learner.name | fallback: "A learner" }} has a new placement.', 'rooster-lms' ) ),
			'promotion_completed' => array( __( 'A promotion was completed', 'rooster-lms' ), __( 'The promotion of {{ organisation.name | fallback: "an organisation" }} was completed.', 'rooster-lms' ) ),
			default => self::filtered_text( $key, true ),
		};
	}

	public static function greeting(): string {
		/* translators: the greeting that opens every message of the notification centre; keep the {{ … }} tokens as they are. Greek: «Γεια σας{{ recipient.greeting_name | before: " " }},» (the first name in the vocative, or no name when its form is uncertain). */
		return '<p>' . __( 'Hello {{ recipient.first_name | fallback: "there" }},', 'rooster-lms' ) . '</p>';
	}

	private static function filtered_text( string $key, bool $staff ): array {
		$entry = self::entry( $key );
		if ( null === $entry ) {
			return array( '', '' );
		}
		$prefix = $staff ? 'staff_' : '';
		return array( (string) ( $entry[ $prefix . 'subject' ] ?? '' ), (string) ( $entry[ $prefix . 'body' ] ?? '' ) );
	}

	public static function reminder_text( Side $side ): array {
		$hello = self::greeting();
		if ( Side::STAFF === $side ) {
			return array(
				'subject' => __( 'Reminder: you teach {{ lesson.title }}', 'rooster-lms' ),
				'body'    => $hello . '<p>' . __( 'You teach the live lesson {{ lesson.title }} on {{ session.when }}.', 'rooster-lms' ) . '</p>{{ message.details }}<p><a href="{{ session.page_url }}">' . __( 'Open the lesson', 'rooster-lms' ) . '</a></p>',
			);
		}
		return array(
			'subject' => __( 'Reminder: {{ lesson.title }}', 'rooster-lms' ),
			'body'    => $hello . '<p>' . __( 'Your live lesson {{ lesson.title }} starts on {{ session.when }}.', 'rooster-lms' ) . '</p>{{ session.join_button }}<p><a href="{{ session.page_url }}">' . __( 'Open the lesson', 'rooster-lms' ) . '</a></p>',
		);
	}

	public static function default_text_in( string $key, Side $side, string $lang ): array {
		$lang = Language::normalize( $lang );
		if ( '' === $lang ) {
			return self::default_text( $key, $side );
		}
		return Switcher::with( $lang, static fn(): array => self::default_text( $key, $side ) );
	}
}

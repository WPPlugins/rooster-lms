<?php

namespace RoosterLMS\Privacy;

use RoosterLMS\Content\ObjectType;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Services;
use RoosterLMS\Enrolment\GrantSource;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Ledger\Event;
use RoosterLMS\Ledger\EventWriter;
use RoosterLMS\Ledger\UnitStats;
use RoosterLMS\Ledger\Verb;
use RoosterLMS\Orgs\Registration\FieldValues;

defined( 'ABSPATH' ) || exit;

final class UserDataRegistry {

	public const BATCH = 1000;

	public const PAGE = 200;

	private const STATS_TABLES = array( 'org_members', 'grants', 'enrolments', 'progress' );

	private ?array $tables = null;

	public function tables(): array {
		if ( null !== $this->tables ) {
			return $this->tables;
		}
		$attempts = __( 'Rooster LMS: quiz attempts', 'rooster-lms' );
		$list     = array(
			new UserTable(
				'quiz_reports',
				'user_id',
				'quiz-attempts',
				$attempts,
				array(
					'attempt_id'  => __( 'Attempt', 'rooster-lms' ),
					'question_id' => __( 'Question (0 = the whole attempt)', 'rooster-lms' ),
					'reason'      => __( 'Reason (1 answer not shown, 2 marking, 3 unclear, 9 something else)', 'rooster-lms' ),
					'message'     => __( 'Message', 'rooster-lms' ),
					'status'      => __( 'Status (1 open, 2 answered, 3 closed)', 'rooster-lms' ),
					'reply'       => __( 'Reply', 'rooster-lms' ),
					'created_at'  => __( 'Reported on', 'rooster-lms' ),
				),
				'id'
			),
			new UserTable(
				'attempt_allowances',
				'user_id',
				'quiz-attempts',
				$attempts,
				array(
					'item_id'    => __( 'Curriculum item', 'rooster-lms' ),
					'cycle'      => __( 'Cycle', 'rooster-lms' ),
					'extra'      => __( 'Extra attempts allowed', 'rooster-lms' ),
					'granted_at' => __( 'Allowed on', 'rooster-lms' ),
				),
				'item_id,cycle'
			),
			new UserTable(
				'answer_corrections',
				'user_id',
				'quiz-attempts',
				$attempts,
				array(
					'attempt_id'      => __( 'Attempt', 'rooster-lms' ),
					'question_id'     => __( 'Question', 'rooster-lms' ),
					'reason'          => __( 'Reason', 'rooster-lms' ),
					'before_response' => __( 'Answer before the correction', 'rooster-lms' ),
					'after_response'  => __( 'Answer after the correction', 'rooster-lms' ),
					'before_points'   => __( 'Points before', 'rooster-lms' ),
					'after_points'    => __( 'Points after', 'rooster-lms' ),
					'corrected_at'    => __( 'Corrected on', 'rooster-lms' ),
				),
				'id'
			),
			new UserTable(
				'regrades',
				'user_id',
				'quiz-attempts',
				$attempts,
				array(
					'attempt_id' => __( 'Attempt', 'rooster-lms' ),
					'before_pct' => __( 'Score before the regrade', 'rooster-lms' ),
					'after_pct'  => __( 'Score after the regrade', 'rooster-lms' ),
					'applied_at' => __( 'Regraded on', 'rooster-lms' ),
				),
				'run_id,attempt_id'
			),
			new UserTable(
				'attempts',
				'user_id',
				'quiz-attempts',
				$attempts,
				array(
					'id'           => __( 'Attempt', 'rooster-lms' ),
					'course_id'    => __( 'Course', 'rooster-lms' ),
					'item_id'      => __( 'Curriculum item', 'rooster-lms' ),
					'cycle'        => __( 'Cycle', 'rooster-lms' ),
					'attempt_no'   => __( 'Attempt number', 'rooster-lms' ),
					'status'       => __( 'Status', 'rooster-lms' ),
					'started_at'   => __( 'Started', 'rooster-lms' ),
					'submitted_at' => __( 'Submitted', 'rooster-lms' ),
					'score_pct'    => __( 'Score', 'rooster-lms' ),
					'result'       => __( 'Result', 'rooster-lms' ),
					'device'       => __( 'Device', 'rooster-lms' ),
					'tz_offset'    => __( 'Time zone offset (minutes)', 'rooster-lms' ),
				),
				'id',
				array( 'attempt_answers' => array( 'attempt_id', 'id' ) )
			),
			new UserTable(
				'certificates',
				'user_id',
				'certificates',
				__( 'Rooster LMS: certificates', 'rooster-lms' ),
				array(
					'code'       => __( 'Verification code', 'rooster-lms' ),
					'kind'       => __( 'Kind (1 course completion, 2 attendance at one date, 3 attendance at a series)', 'rooster-lms' ),
					'course_id'  => __( 'Course', 'rooster-lms' ),
					'source_id'  => __( 'Live date or session', 'rooster-lms' ),
					'cycle'      => __( 'Cycle', 'rooster-lms' ),
					'issued_at'  => __( 'Issued', 'rooster-lms' ),
					'expires_at' => __( 'Expires', 'rooster-lms' ),
					'revoked_at' => __( 'Revoked', 'rooster-lms' ),
				),
				'id'
			),
			new UserTable(
				'feedback_responses',
				'user_id',
				'feedback-responses',
				__( 'Rooster LMS: feedback responses', 'rooster-lms' ),
				array(
					'id'           => __( 'Response', 'rooster-lms' ),
					'form_id'      => __( 'Feedback form', 'rooster-lms' ),
					'course_id'    => __( 'Course', 'rooster-lms' ),
					'section_id'   => __( 'Chapter (0 = end of the course)', 'rooster-lms' ),
					'category_id'  => __( 'Course category (a module or programme completed; 0 = none)', 'rooster-lms' ),
					'attempt_id'   => __( 'Quiz attempt (a self-assessment at the end of a quiz; 0 = none)', 'rooster-lms' ),
					'phase'        => __( 'When (1 = before the results, 2 = after them; 0 = not a quiz end)', 'rooster-lms' ),
					'cycle'        => __( 'Cycle', 'rooster-lms' ),
					'org_id'       => __( 'Organisation', 'rooster-lms' ),
					'lang'         => __( 'Language', 'rooster-lms' ),
					'submitted_at' => __( 'Submitted', 'rooster-lms' ),
					'updated_at'   => __( 'Changed', 'rooster-lms' ),
				),
				'id',
				array( 'feedback_answers' => array( 'response_id', 'id' ) )
			),
			new UserTable(
				'item_progress',
				'user_id',
				'lesson-progress',
				__( 'Rooster LMS: lesson progress', 'rooster-lms' ),
				array(
					'item_id'        => __( 'Curriculum item', 'rooster-lms' ),
					'course_id'      => __( 'Course', 'rooster-lms' ),
					'cycle'          => __( 'Cycle', 'rooster-lms' ),
					'status'         => __( 'Status', 'rooster-lms' ),
					'score'          => __( 'Score', 'rooster-lms' ),
					'attempts'       => __( 'Attempts', 'rooster-lms' ),
					'time_spent_sec' => __( 'Time spent (seconds)', 'rooster-lms' ),
					'started_at'     => __( 'Started', 'rooster-lms' ),
					'completed_at'   => __( 'Completed', 'rooster-lms' ),
				),
				'item_id,cycle'
			),
			new UserTable(
				'progress',
				'user_id',
				'progress',
				__( 'Rooster LMS: progress', 'rooster-lms' ),
				array(
					'course_id'        => __( 'Course', 'rooster-lms' ),
					'cycle'            => __( 'Cycle', 'rooster-lms' ),
					'status'           => __( 'Status', 'rooster-lms' ),
					'percent'          => __( 'Percent complete', 'rooster-lms' ),
					'score'            => __( 'Score', 'rooster-lms' ),
					'started_at'       => __( 'Started', 'rooster-lms' ),
					'completed_at'     => __( 'Completed', 'rooster-lms' ),
					'last_activity_at' => __( 'Last activity', 'rooster-lms' ),
					'expires_at'       => __( 'Expires', 'rooster-lms' ),
				),
				'course_id,cycle'
			),
			new UserTable(
				'enrol_requests',
				'user_id',
				'enrolments',
				__( 'Rooster LMS: enrolments', 'rooster-lms' ),
				array(
					'course_id'     => __( 'Course', 'rooster-lms' ),
					'org_id'        => __( 'Organisation', 'rooster-lms' ),
					'status'        => __( 'Status', 'rooster-lms' ),
					'note'          => __( 'Note', 'rooster-lms' ),
					'requested_at'  => __( 'Asked on', 'rooster-lms' ),
					'decision_note' => __( 'Reply', 'rooster-lms' ),
					'decided_at'    => __( 'Answered', 'rooster-lms' ),
				),
				'id'
			),
			new UserTable(
				'enrolments',
				'user_id',
				'enrolments',
				__( 'Rooster LMS: enrolments', 'rooster-lms' ),
				array(
					'course_id'    => __( 'Course', 'rooster-lms' ),
					'status'       => __( 'Status', 'rooster-lms' ),
					'cycle'        => __( 'Cycle', 'rooster-lms' ),
					'enrolled_at'  => __( 'Enrolled', 'rooster-lms' ),
					'access_until' => __( 'Access until', 'rooster-lms' ),
					'ended_at'     => __( 'Ended', 'rooster-lms' ),
				),
				'id'
			),
			new UserTable(
				'grants',
				'user_id',
				'course-assignments',
				__( 'Rooster LMS: course assignments', 'rooster-lms' ),
				array(
					'org_id'     => __( 'Organisation', 'rooster-lms' ),
					'course_id'  => __( 'Course', 'rooster-lms' ),
					'sources'    => __( 'Sources', 'rooster-lms' ),
					'granted_at' => __( 'Assigned', 'rooster-lms' ),
					'revoked_at' => __( 'Removed', 'rooster-lms' ),
					'due_at'     => __( 'Due', 'rooster-lms' ),
					'expires_at' => __( 'Expires', 'rooster-lms' ),
				),
				'id'
			),
			new UserTable(
				'role_assignments',
				'user_id',
				'organisation-roles',
				__( 'Rooster LMS: roles in organisation units', 'rooster-lms' ),
				array(
					'org_id'     => __( 'Organisation', 'rooster-lms' ),
					'unit_id'    => __( 'Unit', 'rooster-lms' ),
					'roles'      => __( 'Roles', 'rooster-lms' ),
					'starts_on'  => __( 'From', 'rooster-lms' ),
					'ends_on'    => __( 'Until', 'rooster-lms' ),
					'created_at' => __( 'Assigned', 'rooster-lms' ),
					'revoked_at' => __( 'Revoked', 'rooster-lms' ),
				),
				'id'
			),
			new UserTable(
				'offering_enrolments',
				'user_id',
				'offerings',
				__( 'Rooster LMS: offerings', 'rooster-lms' ),
				array(
					'offering_id' => __( 'Offering', 'rooster-lms' ),
					'course_id'   => __( 'Course', 'rooster-lms' ),
					'cycle'       => __( 'Cycle', 'rooster-lms' ),
					'status'      => __( 'Status', 'rooster-lms' ),
					'joined_at'   => __( 'Joined', 'rooster-lms' ),
					'left_at'     => __( 'Left', 'rooster-lms' ),
				),
				'id'
			),
			new UserTable(
				'cohort_members',
				'user_id',
				'cohort-memberships',
				__( 'Rooster LMS: cohort memberships', 'rooster-lms' ),
				array(
					'cohort_id' => __( 'Cohort', 'rooster-lms' ),
					'joined_at' => __( 'Joined', 'rooster-lms' ),
					'left_at'   => __( 'Left', 'rooster-lms' ),
				),
				'cohort_id'
			),
			new UserTable(
				'member_placements',
				'user_id',
				'organisation-units',
				__( 'Rooster LMS: organisation units', 'rooster-lms' ),
				array(
					'org_id'    => __( 'Organisation', 'rooster-lms' ),
					'unit_id'   => __( 'Unit', 'rooster-lms' ),
					'joined_at' => __( 'Joined', 'rooster-lms' ),
					'left_at'   => __( 'Left', 'rooster-lms' ),
				),
				'id'
			),
			new UserTable(
				'member_field_values',
				'user_id',
				'organisation-fields',
				__( 'Rooster LMS: registration fields', 'rooster-lms' ),
				array(
					'org_id'     => __( 'Organisation', 'rooster-lms' ),
					'field_id'   => __( 'Field', 'rooster-lms' ),
					'value'      => __( 'Value', 'rooster-lms' ),
					'updated_at' => __( 'Last updated', 'rooster-lms' ),
				),
				'org_id'
			),
			new UserTable(
				'org_members',
				'user_id',
				'organisation-memberships',
				__( 'Rooster LMS: organisation memberships', 'rooster-lms' ),
				array(
					'org_id'       => __( 'Organisation', 'rooster-lms' ),
					'roles'        => __( 'Roles', 'rooster-lms' ),
					'status'       => __( 'Staff status', 'rooster-lms' ),
					'location_id'  => __( 'Location', 'rooster-lms' ),
					'job_role_id'  => __( 'Job role', 'rooster-lms' ),
					'active_until' => __( 'Active until', 'rooster-lms' ),
					'joined_at'    => __( 'Joined', 'rooster-lms' ),
					'left_at'      => __( 'Left', 'rooster-lms' ),
				),
				'org_id'
			),
			new UserTable(
				'course_staff',
				'user_id',
				'course-staff',
				__( 'Rooster LMS: course staff', 'rooster-lms' ),
				array(
					'course_id' => __( 'Course', 'rooster-lms' ),
					'role'      => __( 'Role', 'rooster-lms' ),
				),
				'course_id'
			),
			new UserTable(
				'notifications',
				'recipient_id',
				'notifications',
				__( 'Rooster LMS: notifications', 'rooster-lms' ),
				array(
					'notif_key'       => __( 'E-mail', 'rooster-lms' ),
					'org_id'          => __( 'Organisation', 'rooster-lms' ),
					'status'          => __( 'Status', 'rooster-lms' ),
					'first_change_at' => __( 'Queued', 'rooster-lms' ),
					'sent_at'         => __( 'Sent', 'rooster-lms' ),
				),
				'id'
			),
			new UserTable(
				'import_archive',
				'user_id',
				'imported-records',
				__( 'Rooster LMS: imported records', 'rooster-lms' ),
				array(
					'source_lms'   => __( 'Source', 'rooster-lms' ),
					'source_table' => __( 'Source table', 'rooster-lms' ),
					'source_key'   => __( 'Source key', 'rooster-lms' ),
					'archived_at'  => __( 'Archived', 'rooster-lms' ),
					'payload'      => __( 'Record', 'rooster-lms' ),
				),
				'id'
			),
			new UserTable(
				'events',
				'user_id',
				'learning-events',
				__( 'Rooster LMS: learning events', 'rooster-lms' ),
				array(
					'occurred_at' => __( 'Date', 'rooster-lms' ),
					'verb'        => __( 'Event', 'rooster-lms' ),
					'course_id'   => __( 'Course', 'rooster-lms' ),
					'item_id'     => __( 'Curriculum item', 'rooster-lms' ),
					'org_id'      => __( 'Organisation', 'rooster-lms' ),
					'cycle'       => __( 'Cycle', 'rooster-lms' ),
					'value'       => __( 'Value', 'rooster-lms' ),
				),
				'id'
			),
			new UserTable(
				'attendance',
				'user_id',
				'attendance',
				__( 'Rooster LMS: attendance', 'rooster-lms' ),
				array(
					'occurrence_id' => __( 'Live session date', 'rooster-lms' ),
					'status'        => __( 'Status', 'rooster-lms' ),
					'method'        => __( 'Method', 'rooster-lms' ),
					'marked_at'     => __( 'Marked', 'rooster-lms' ),
				),
				'occurrence_id'
			),
			new UserTable(
				'plan_suspensions',
				'user_id',
				'plans',
				__( 'Rooster LMS: plans', 'rooster-lms' ),
				array(
					'assignment_id' => __( 'Plan assignment', 'rooster-lms' ),
					'course_id'     => __( 'Course', 'rooster-lms' ),
					'suspended_at'  => __( 'Suspended', 'rooster-lms' ),
				),
				'assignment_id,grant_id'
			),
			new UserTable(
				'plan_assignments',
				'user_id',
				'plans',
				__( 'Rooster LMS: plans', 'rooster-lms' ),
				array(
					'plan_id'   => __( 'Plan', 'rooster-lms' ),
					'status'    => __( 'Status', 'rooster-lms' ),
					'starts_at' => __( 'Starts', 'rooster-lms' ),
					'ends_at'   => __( 'Ends', 'rooster-lms' ),
				),
				'id'
			),
			new UserTable(
				'sales',
				'user_id',
				'purchases',
				__( 'Rooster LMS: purchases', 'rooster-lms' ),
				array(
					'order_id'     => _x( 'Order', 'WooCommerce order', 'rooster-lms' ),
					'offer_id'     => __( 'Offer', 'rooster-lms' ),
					'state'        => __( 'Status', 'rooster-lms' ),
					'access_until' => __( 'Access until', 'rooster-lms' ),
					'created_at'   => __( 'Date', 'rooster-lms' ),
				),
				'id'
			),
			new UserTable(
				'structure_ops',
				'user_id',
				'structure-changes',
				__( 'Rooster LMS: structure changes', 'rooster-lms' ),
				array(),
				'id'
			),
			new UserTable(
				'ui_prefs',
				'user_id',
				'admin-preferences',
				__( 'Rooster LMS: admin preferences', 'rooster-lms' ),
				array(
					'pref_key'   => __( 'Preference', 'rooster-lms' ),
					'value'      => __( 'Value', 'rooster-lms' ),
					'updated_at' => __( 'Updated', 'rooster-lms' ),
				),
				'pref_key'
			),
			new UserTable(
				'message_log',
				'user_id',
				'notification-log',
				__( 'Rooster LMS: notification log', 'rooster-lms' ),
				array(
					'msg_key'    => __( 'Notification', 'rooster-lms' ),
					'state'      => __( 'State', 'rooster-lms' ),
					'lang'       => __( 'Language', 'rooster-lms' ),
					'created_at' => __( 'Prepared', 'rooster-lms' ),
					'sent_at'    => __( 'Sent', 'rooster-lms' ),
					'opened_at'  => __( 'Opened', 'rooster-lms' ),
					'clicked_at' => __( 'Clicked', 'rooster-lms' ),
				),
				'id'
			),
			new UserTable(
				'people',
				'user_id',
				'language',
				__( 'Rooster LMS: language', 'rooster-lms' ),
				array(
					'lang'                => __( 'Language', 'rooster-lms' ),
					'time_factor'         => __( 'Time allowed (percent of each time limit; 0 = no time limit)', 'rooster-lms' ),
					'notify_offers'       => __( 'E-mails about related lessons (0 not asked, 1 yes, 2 no, 3 soft opt-in at checkout)', 'rooster-lms' ),
					'notify_offers_at'    => __( 'Answer given on', 'rooster-lms' ),
					'notify_offers_src'   => __( 'Answer given through (1 checkout, 2 settings, 3 unsubscribe link, 4 administrator, 5 import, 6 registration)', 'rooster-lms' ),
					'notify_service'      => __( 'Service e-mails switched off (1 reminders, 2 changes, 4 recordings)', 'rooster-lms' ),
					'phone'               => __( 'Phone (from the registration form)', 'rooster-lms' ),
					'privacy_accepted_at' => __( 'Privacy policy accepted on', 'rooster-lms' ),
					'privacy_page_id'     => __( 'Privacy policy page accepted (page ID)', 'rooster-lms' ),
					'terms_accepted_at'   => __( 'Terms and conditions accepted on', 'rooster-lms' ),
					'terms_page_id'       => __( 'Terms and conditions page accepted (page ID)', 'rooster-lms' ),
					'email_changed_at'    => __( 'E-mail address last changed on', 'rooster-lms' ),
				),
				'user_id',
				array(),
				true
			),
		);
		$filtered     = apply_filters( 'rooster_lms_user_data_tables', $list );
		$this->tables = array();
		foreach ( is_array( $filtered ) ? $filtered : $list as $table ) {
			if ( $table instanceof UserTable && 1 === preg_match( '/^[a-z0-9_]+$/', $table->table . $table->column ) ) {
				$this->tables[] = $table;
			}
		}
		return $this->tables;
	}

	public function purge_user( int $user_id, string $why, float $deadline, int $batch_cap = 0 ): PurgeResult {
		if ( $user_id <= 0 ) {
			return new PurgeResult( array(), true );
		}
		do_action( 'rooster_lms_user_purging', $user_id, $why );
		Services::members()->offboard( $user_id, Actor::system() );
		global $wpdb;
		$live = null !== Db::value( 'SELECT ID FROM %i WHERE ID = %d /* outside-tx */', $wpdb->users, $user_id );
		$rows = array();
		$done = true;
		foreach ( $this->tables() as $t ) {
			$batches = 0;
			while ( true ) {
				if ( microtime( true ) >= $deadline || ( $batch_cap > 0 && $batches >= $batch_cap ) ) {
					$done = $done && 0 === $this->count( $t, $user_id, $live );
					break;
				}
				++$batches;
				$deleted = $this->purge_batch( $t, $user_id, $live );
				foreach ( $deleted as $table => $n ) {
					$rows[ $table ] = ( $rows[ $table ] ?? 0 ) + $n;
				}
				if ( ( $deleted[ $t->table ] ?? 0 ) < self::BATCH || ( $t->keep_row_for_live_user && $live ) ) {
					break;
				}
			}
		}
		$rows = array_filter( $rows );
		if ( $done ) {
			$total = array_sum( $rows );
			Transaction::run(
				static function () use ( $user_id, $rows, $why, $total ): void {
					if ( $total > 0 ) {
						( new EventWriter() )->record( new Event( Verb::USER_PURGED, Actor::system(), 0, 0, 0, 0, 0, (float) $total, $user_id ) );
					}
					Transaction::after_commit(
						static function () use ( $user_id, $rows, $why ): void {
							do_action( 'rooster_lms_user_purged', $user_id, $rows, $why );
						}
					);
				}
			);
		}
		Services::reset();
		return new PurgeResult( $rows, $done );
	}

	public function export_page( UserTable $t, int $user_id, int $page ): array {
		if ( $user_id <= 0 ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}
		global $wpdb;
		$order    = array_values( array_filter( explode( ',', $t->order_by ), static fn( string $c ): bool => 1 === preg_match( '/^[a-z_]+$/', $c ) ) );
		$order    = array() === $order ? array( $t->column ) : $order;
		$sql      = SqlPart::of( 'SELECT * FROM %i WHERE %i = %d /* outside-tx */ ORDER BY ', Db::table( $t->table ), $t->column, $user_id )->add( SqlPart::join( ', ', array_map( static fn( string $c ): SqlPart => SqlPart::of( '%i', $c ), $order ) ) )->add( SqlPart::of( ' LIMIT %d OFFSET %d', self::PAGE, max( 0, $page - 1 ) * self::PAGE ) );
		$rows     = Db::rows( $sql );
		if ( 'member_field_values' === $t->table ) {
			return array(
				'data' => self::field_items( $t, $user_id, $page, $rows ),
				'done' => count( $rows ) < self::PAGE,
			);
		}
		$answers  = array();
		$withheld = array();
		if ( 'attempts' === $t->table && array() !== $rows ) {
			$ids = array_map( static fn( array $r ): int => (int) $r['id'], $rows );
			foreach ( $rows as $row ) {
				if ( \RoosterLMS\Assessment\Attempt::from_row( $row )->withheld() ) {
					$withheld[ (int) $row['id'] ] = true;
				}
			}
			foreach ( Db::rows( 'SELECT attempt_id, question_id, response, verdict, points, feedback, hidden_ms, first_input_ms, last_change_ms, changes, confidence FROM %i WHERE attempt_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') ORDER BY attempt_id, question_id /* outside-tx */', array_merge( array( Db::table( 'attempt_answers' ) ), $ids ) ) as $a ) {
				if ( isset( $withheld[ (int) $a['attempt_id'] ] ) ) {
					$answers[ (int) $a['attempt_id'] ][] = sprintf(
						/* translators: 1: question ID, 2: the answer as stored (JSON). */
						__( 'Question %1$d: %2$s', 'rooster-lms' ),
						(int) $a['question_id'],
						(string) $a['response']
					) . self::measures_text( $a );
					continue;
				}
				$answers[ (int) $a['attempt_id'] ][] = sprintf(
					/* translators: 1: question ID, 2: the answer as stored (JSON), 3: verdict number, 4: points. */
					__( 'Question %1$d: %2$s (verdict %3$d, points %4$s)', 'rooster-lms' ),
					(int) $a['question_id'],
					(string) $a['response'],
					(int) $a['verdict'],
					null === $a['points'] ? '–' : (string) $a['points']
				) . ( null !== $a['feedback'] && '' !== (string) $a['feedback'] ? ' ' . __( 'Feedback:', 'rooster-lms' ) . ' ' . (string) $a['feedback'] : '' ) . self::measures_text( $a );
			}
		}
		if ( 'feedback_responses' === $t->table && array() !== $rows ) {
			$ids = array_map( static fn( array $r ): int => (int) $r['id'], $rows );
			foreach ( Db::rows( 'SELECT response_id, question_id, response FROM %i WHERE response_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') ORDER BY response_id, question_id /* outside-tx */', array_merge( array( Db::table( 'feedback_answers' ) ), $ids ) ) as $a ) {
				$answers[ (int) $a['response_id'] ][] = sprintf(
					/* translators: 1: question ID, 2: the answer as stored (JSON). */
					__( 'Question %1$d: %2$s', 'rooster-lms' ),
					(int) $a['question_id'],
					(string) $a['response']
				);
			}
		}
		$courses = array();
		foreach ( $rows as $row ) {
			if ( isset( $row['course_id'] ) && (int) $row['course_id'] > 0 ) {
				$courses[] = (int) $row['course_id'];
			}
		}
		$titles = array() === $courses ? array() : Services::posts()->titles( ObjectType::COURSE, $courses );
		$items  = array();
		foreach ( $rows as $i => $row ) {
			$data = array();
			foreach ( $t->export_columns as $column => $label ) {
				if ( ! array_key_exists( $column, $row ) || null === $row[ $column ] || '' === (string) $row[ $column ] ) {
					continue;
				}
				if ( isset( $withheld[ (int) ( $row['id'] ?? 0 ) ] ) && in_array( $column, array( 'score_pct', 'result', 'status' ), true ) ) {
					continue;
				}
				if ( 'attempts' === $t->table && ( 'device' === $column || 'tz_offset' === $column ) ) {
					if ( 0 === (int) ( $row['device'] ?? 0 ) && 0 === (int) ( $row['tz_offset'] ?? 0 ) ) {
						continue;
					}
					if ( 'device' === $column ) {
						$data[] = array(
							'name'  => $label,
							'value' => self::device_label( (int) $row['device'] ),
						);
						continue;
					}
				}
				$value = (string) $row[ $column ];
				if ( 'course_id' === $column && isset( $titles[ (int) $value ] ) ) {
					$value = $titles[ (int) $value ]['title'] . ' (#' . $value . ')';
				}
				if ( 'grants' === $t->table && 'sources' === $column ) {
					$value = implode( ', ', GrantSource::labels( (int) $value ) );
					if ( '' === $value ) {
						continue;
					}
				}
				$data[] = array(
					'name'  => $label,
					'value' => $value,
				);
			}
			if ( ( 'attempts' === $t->table || 'feedback_responses' === $t->table ) && isset( $answers[ (int) $row['id'] ] ) ) {
				$data[] = array(
					'name'  => __( 'Answers', 'rooster-lms' ),
					'value' => implode( "\n", $answers[ (int) $row['id'] ] ),
				);
			}
			$items[] = array(
				'group_id'    => 'rooster-lms-' . $t->group_id,
				'group_label' => $t->group_label,
				'item_id'     => 'rooster-lms-' . $t->table . '-' . ( ( $page - 1 ) * self::PAGE + $i + 1 ),
				'data'        => $data,
			);
		}
		return array(
			'data' => $items,
			'done' => count( $rows ) < self::PAGE,
		);
	}

	private static function measures_text( array $a ): string {
		$ms = static fn( $v ): string => null === $v ? '–' : (string) (int) $v;
		if ( null === ( $a['hidden_ms'] ?? null ) && null === ( $a['first_input_ms'] ?? null ) && null === ( $a['last_change_ms'] ?? null ) && 0 === (int) ( $a['changes'] ?? 0 ) && 0 === (int) ( $a['confidence'] ?? 0 ) ) {
			return '';
		}
		return ' ' . sprintf(
			/* translators: 1: milliseconds the page was hidden, 2: milliseconds to the first interaction, 3: milliseconds to the last change, 4: number of answer changes, 5: confidence (0 not asked, 1 guessing, 2 think so, 3 sure). */
			__( 'Measured: hidden %1$s ms, first input %2$s ms, last change %3$s ms, %4$d changes, confidence %5$d.', 'rooster-lms' ),
			$ms( $a['hidden_ms'] ?? null ),
			$ms( $a['first_input_ms'] ?? null ),
			$ms( $a['last_change_ms'] ?? null ),
			(int) ( $a['changes'] ?? 0 ),
			(int) ( $a['confidence'] ?? 0 )
		);
	}

	private static function device_label( int $device ): string {
		return match ( $device ) {
			\RoosterLMS\Assessment\Attempt::DEVICE_PHONE => __( 'Phone', 'rooster-lms' ),
			\RoosterLMS\Assessment\Attempt::DEVICE_TABLET => __( 'Tablet', 'rooster-lms' ),
			\RoosterLMS\Assessment\Attempt::DEVICE_DESKTOP => __( 'Desktop', 'rooster-lms' ),
			default => __( 'Unknown', 'rooster-lms' ),
		};
	}

	private static function field_items( UserTable $t, int $user_id, int $page, array $rows ): array {
		if ( array() === $rows ) {
			return array();
		}
		$orgs = Services::org_repo()->get_many( array_map( static fn( array $r ): int => (int) $r['org_id'], $rows ) );
		$lang = Services::notifier()->language_of( $user_id, (int) $rows[0]['org_id'] );
		return (array) Switcher::with(
			$lang,
			static function () use ( $t, $page, $rows, $orgs, $lang ): array {
				$items = array();
				foreach ( $rows as $i => $row ) {
					$org  = $orgs[ (int) $row['org_id'] ] ?? null;
					$line = null === $org
						? array(
							'label' => __( 'Deleted field', 'rooster-lms' ),
							'value' => (string) $row['value'],
						)
						: FieldValues::describe( $org, (int) $row['field_id'], (string) $row['value'], $lang );
					$items[] = array(
						'group_id'    => 'rooster-lms-' . $t->group_id,
						'group_label' => $t->group_label,
						'item_id'     => 'rooster-lms-' . $t->table . '-' . ( ( $page - 1 ) * self::PAGE + $i + 1 ),
						'data'        => array(
							array(
								'name'  => __( 'Organisation', 'rooster-lms' ),
								'value' => null === $org ? '#' . (int) $row['org_id'] : $org->name,
							),
							array(
								'name'  => __( 'Field', 'rooster-lms' ),
								'value' => $line['label'],
							),
							array(
								'name'  => __( 'Value', 'rooster-lms' ),
								'value' => $line['value'],
							),
							array(
								'name'  => __( 'Last updated', 'rooster-lms' ),
								'value' => (string) $row['updated_at'],
							),
						),
					);
				}
				return $items;
			}
		);
	}

	public function counts_for_user( int $user_id ): array {
		global $wpdb;
		$live = $user_id > 0 && null !== Db::value( 'SELECT ID FROM %i WHERE ID = %d /* outside-tx */', $wpdb->users, $user_id );
		$out  = array();
		foreach ( $this->tables() as $t ) {
			$out[ $t->table ] = $this->count( $t, $user_id, $live );
			foreach ( $t->children as $child => $link ) {
				$out[ $child ] = (int) Db::value( 'SELECT COUNT(*) FROM %i c JOIN %i p ON p.%i = c.%i WHERE p.%i = %d /* outside-tx */', Db::table( $child ), Db::table( $t->table ), $link[1], $link[0], $t->column, $user_id );
			}
		}
		return $out;
	}

	public function forget(): void {
		$this->tables = null;
	}

	private function purge_batch( UserTable $t, int $user_id, bool $live ): array {
		return (array) Transaction::run(
			static function () use ( $t, $user_id, $live ): array {
			if ( $live ) {
					Services::people()->lock( $user_id );
				}
				$stats = in_array( $t->table, self::STATS_TABLES, true ) ? UnitStats::begin( 0, array( $user_id ) ) : null;
				$out   = array();
				if ( $t->keep_row_for_live_user && $live ) {
					$out[ $t->table ] = Db::query( "UPDATE %i SET lang = '', name_key = '', time_factor = 100, notify_offers = IF( notify_offers = 2, 2, 0 ), notify_offers_at = NULL, notify_offers_src = 0, notify_service = 0, phone = '', privacy_accepted_at = NULL, privacy_page_id = NULL, terms_accepted_at = NULL, terms_page_id = NULL, email_verified = '', email_changed_at = NULL WHERE %i = %d AND ( lang <> '' OR name_key <> '' OR time_factor <> 100 OR notify_offers NOT IN (0, 2) OR notify_offers_at IS NOT NULL OR notify_offers_src <> 0 OR notify_service <> 0 OR phone <> '' OR privacy_accepted_at IS NOT NULL OR terms_accepted_at IS NOT NULL OR email_verified <> '' OR email_changed_at IS NOT NULL )", Db::table( $t->table ), $t->column, $user_id );
					return $out;
				}
				if ( array() !== $t->children ) {
					$parent = array_values( $t->children )[0][1];
					$ids    = array_map( 'intval', Db::col( 'SELECT %i FROM %i WHERE %i = %d ORDER BY %i LIMIT %d FOR UPDATE', $parent, Db::table( $t->table ), $t->column, $user_id, $parent, self::BATCH ) );
					if ( array() === $ids ) {
						return array( $t->table => 0 );
					}
					foreach ( $t->children as $child => $link ) {
						$out[ $child ] = Db::query( 'DELETE FROM %i WHERE %i IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Db::table( $child ), $link[0] ), $ids ) );
					}
					$out[ $t->table ] = Db::query( 'DELETE FROM %i WHERE %i IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Db::table( $t->table ), $parent ), $ids ) );
					if ( null !== $stats ) {
						UnitStats::finish( $stats );
					}
					return $out;
				}
				if ( 'course_staff' === $t->table ) {
					$courses          = array_map( 'intval', Db::col( 'SELECT course_id FROM %i WHERE user_id = %d ORDER BY course_id LIMIT %d FOR UPDATE', Db::table( 'course_staff' ), $user_id, self::BATCH ) );
					$out[ $t->table ] = array() === $courses ? 0 : Db::query( 'DELETE FROM %i WHERE user_id = %d AND course_id IN (' . implode( ',', array_fill( 0, count( $courses ), '%d' ) ) . ')', array_merge( array( Db::table( 'course_staff' ), $user_id ), $courses ) );
					Services::course_staff()->repair( $courses );
					return $out;
				}
				if ( 'structure_ops' === $t->table ) {
					$out[ $t->table ] = Db::query( 'DELETE FROM %i WHERE user_id = %d OR receipt LIKE %s OR result LIKE %s LIMIT %d', Db::table( $t->table ), $user_id, self::receipt_like( $user_id ), self::result_like( $user_id ), self::BATCH );
					return $out;
				}
				$out[ $t->table ] = Db::query( 'DELETE FROM %i WHERE %i = %d LIMIT %d', Db::table( $t->table ), $t->column, $user_id, self::BATCH );
				if ( null !== $stats ) {
					UnitStats::finish( $stats );
				}
				return $out;
			}
		);
	}

	private function count( UserTable $t, int $user_id, bool $live ): int {
		if ( $t->keep_row_for_live_user && $live ) {
			return (int) Db::value( "SELECT COUNT(*) FROM %i WHERE %i = %d AND ( lang <> '' OR name_key <> '' OR time_factor <> 100 OR notify_offers NOT IN (0, 2) OR notify_offers_at IS NOT NULL OR notify_offers_src <> 0 OR notify_service <> 0 OR phone <> '' OR privacy_accepted_at IS NOT NULL OR terms_accepted_at IS NOT NULL OR email_verified <> '' OR email_changed_at IS NOT NULL ) /* outside-tx */", Db::table( $t->table ), $t->column, $user_id );
		}
		if ( 'structure_ops' === $t->table ) {
			return (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE ( user_id = %d OR receipt LIKE %s OR result LIKE %s ) /* outside-tx */', Db::table( $t->table ), $user_id, self::receipt_like( $user_id ), self::result_like( $user_id ) );
		}
		return (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE %i = %d /* outside-tx */', Db::table( $t->table ), $t->column, $user_id );
	}

	private static function receipt_like( int $user_id ): string {
		global $wpdb;
		return '%' . $wpdb->esc_like( '"user_id":' . $user_id . ',' ) . '%';
	}

	private static function result_like( int $user_id ): string {
		global $wpdb;
		return '%' . $wpdb->esc_like( '"user":' . $user_id . ',' ) . '%';
	}
}

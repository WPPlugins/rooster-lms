<?php

namespace RoosterLMS\Admin;

use RoosterLMS\Categories\CategoryTaxonomy;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Domain\Uses;
use RoosterLMS\Enrolment\ChangeResult;
use RoosterLMS\Live\ProviderErrors;

defined( 'ABSPATH' ) || exit;

final class Notices {

	public const ARG = 'rooster_lms_notice';

	public const PROVIDER_MESSAGE = 'live_provider_message';

	private const PROVIDER_TTL = 300;

	public const DETAIL = 'rooster_lms_notice_detail';

	private const DETAIL_TTL = 300;

	private const DETAIL_ITEMS = 200;

	private const DETAIL_ITEMS_SHOWN = 20;

	private const BULK_KEYS = array( 'bulk_archived', 'bulk_restored', 'bulk_deleted', 'bulk_trashed', 'w2_bulk_updated', 'cs_learners_removed', 'cs_course_marked', 'cs_course_marked_completed', 'cl_requests_approved', 'cl_requests_rejected' );

	private const KEYS = array(
		'org_saved'                     => 'success',
		'member_added'                  => 'success',
		'member_saved'                  => 'success',
		'member_unchanged'              => 'info',
		'member_removed'                => 'success',
		'catalogue_saved'               => 'success',
		'grant_added'                   => 'success',
		'grant_unchanged'               => 'info',
		'grant_revoked'                 => 'success',
		'user_not_found'                => 'error',
		'categories_rebuild_queued'     => 'success',
		'categories_remirror_queued'    => 'success',
		'categories_checked'            => 'success',
		'categories_counts_checked'     => 'success',
		'categories_repaired'           => 'success',
		'categories_repair_differs'     => 'warning',
		'categories_repair_queued'      => 'info',
		'category_parent_kept'          => 'warning',
		'settings_purge_cache'          => 'warning',
		'nothing_changed'               => 'info',
		'change_applied'                => 'success',
		'change_queued'                 => 'info',
		'job_role_added'                => 'success',
		'job_role_saved'                => 'success',
		'job_role_archived'             => 'success',
		'job_role_deleted'              => 'success',
		'job_roles_ordered'             => 'success',
		'audience_added'                => 'success',
		'audience_saved'                => 'success',
		'audience_deleted'              => 'success',
		'template_added'                => 'success',
		'template_saved'                => 'success',
		'template_deleted'              => 'success',
		'rules_saved'                   => 'success',
		'branding_saved'                => 'success',
		'signatures_saved'              => 'success',
		'location_added'                => 'success',
		'location_saved'                => 'success',
		'location_archived'             => 'success',
		'registration_saved'            => 'success',
		'org_settings_saved'            => 'success',
		'org_tab_saved'                 => 'success',
		'catalogue_category_added'      => 'success',
		'notifications_sent'            => 'success',
		'bulk_started'                  => 'success',
		'import_started'                => 'success',
		'undo_started'                  => 'success',
		'undo_not_confirmed'            => 'error',
		'run_paused'                    => 'success',
		'run_resumed'                   => 'success',
		'run_cancelled'                 => 'success',
		'audiences_need_confirmation'   => 'warning',
		'prerequisite_cycle'            => 'error',
		'prerequisite_self'             => 'error',
		'prerequisite_not_found'        => 'error',
		'prerequisite_too_many'         => 'error',
		'unlock_days_invalid'           => 'error',
		'unlock_at_invalid'             => 'error',
		'certificate_template_invalid'  => 'error',
		'quiz_settings_invalid'         => 'error',
		'staff_role_invalid'            => 'error',
		'regrade_previewed'             => 'success',
		'regrade_preview_queued'        => 'info',
		'regrade_nothing'               => 'info',
		'regrade_apply_started'         => 'success',
		'attempt_graded'                => 'success',
		'attempt_grade_saved'           => 'success',
		'grade_points_invalid'          => 'error',
		'grade_feedback_invalid'        => 'error',
		'certificate_revoked'           => 'success',
		'certificate_restored'          => 'success',
		'certificates_backfill_started' => 'success',
		'privacy_cleaned'               => 'success',
		'privacy_clean_continues'       => 'info',
		'cycle_started'                 => 'success',
		'reeval_previewed'              => 'success',
		'reeval_preview_queued'         => 'info',
		'reeval_nothing'                => 'info',
		'reeval_apply_started'          => 'success',
		'quiz_keys_missing'             => 'error',
		'quiz_versions_created'         => 'info',
		'curriculum_stale'              => 'warning',
		'policy_saved'                  => 'success',
		'policy_cleared'                => 'success',
		'policy_bad_value'              => 'error',
		'policy_window_order'           => 'error',
		'policy_needs_sequential'       => 'error',
		'cohort_added'                  => 'success',
		'cohort_saved'                  => 'success',
		'cohort_archived'               => 'success',
		'cohort_dates_invalid'          => 'error',
		'cohort_name_invalid'           => 'error',
		'cohort_members_saved'          => 'success',
		'accommodation_saved'           => 'success',
		'feedback_form_saved'           => 'success',
		'feedback_not_a_survey'         => 'error',
		'feedback_scope_invalid'        => 'error',
		'feedback_category_invalid'     => 'error',
		'feedback_wizard_done'          => 'success',
		'feedback_wizard_nothing'       => 'error',
		'feedback_privacy_locked'       => 'error',
		'feedback_unit_locked'          => 'error',
		'release_done'                  => 'success',
		'release_queued'                => 'info',
		'release_nothing'               => 'info',
		'account_page_created'          => 'success',
		'account_page_exists'           => 'info',
		'verify_page_created'           => 'success',
		'verify_page_exists'            => 'info',
		'live_session_created'          => 'success',
		'live_session_saved'            => 'success',
		'live_session_cancelled'        => 'success',
		'live_occurrence_cancelled'     => 'success',
		'live_session_trashed'          => 'success',
		'live_settings_saved'           => 'success',
		'live_inv_settings_saved'       => 'success',
		'invitation_stopped'            => 'success',
		'invitations_stopped'           => 'success',
		'live_invalid_title'            => 'error',
		'live_invalid_time'             => 'error',
		'live_invalid_recurrence'       => 'error',
		'live_invalid_link'             => 'error',
		'live_invalid_placement'        => 'error',
		'live_invalid_provider'         => 'error',
		'live_invalid_orgs'             => 'error',
		'live_invalid_certificate'      => 'error',
		'live_certificates_queued'      => 'success',
		'live_no_host_link'             => 'error',
		'live_eroom_owned'              => 'error',
		'live_session_resynced'         => 'success',
		'live_provider_message'         => 'error',
		'account_connected'             => 'success',
		'account_disconnected'          => 'success',
		'demo_installed'                => 'success',
		'demo_installed_partly'         => 'warning',
		'demo_exists'                   => 'info',
		'demo_failed'                   => 'error',
		'demo_removed'                  => 'success',
		'account_refreshed'             => 'success',
		'account_bad_key'               => 'error',
		'account_bad_hub'               => 'error',
		'account_refused'               => 'error',
		'account_unreachable'           => 'warning',
		'signup_started'                => 'info',
		'signup_invalid_email'          => 'error',
		'signup_missing_fields'         => 'error',
		'signup_rate_limited'           => 'warning',
		'signup_closed'                 => 'warning',
		'signup_unreachable'            => 'warning',
		'signup_failed'                 => 'error',
		'signup_pending'                => 'info',
		'signup_pending_approval'       => 'info',
		'signup_connected'              => 'success',
		'signup_pair_failed'            => 'warning',
		'signup_expired'                => 'warning',
		'signup_rejected'               => 'error',
		'signup_mismatch'               => 'error',
		'signup_cancelled'              => 'info',
		'course_links_refused'          => 'error',
		'unit_added'                    => 'success',
		'unit_saved'                    => 'success',
		'unit_archived'                 => 'success',
		'unit_moved'                    => 'success',
		'unit_pool_saved'               => 'success',
		'levels_saved'                  => 'success',
		'template_applied'              => 'success',
		'role_assigned'                 => 'success',
		'role_revoked'                  => 'success',
		'unit_has_children'             => 'error',
		'unit_too_deep'                 => 'error',
		'unit_cycle'                    => 'error',
		'unit_pool_refused'             => 'error',
		'unit_pool_nested'              => 'error',
		'unit_pool_full'                => 'error',
		'levels_invalid'                => 'error',
		'levels_in_use'                 => 'error',
		'role_level_refused'            => 'error',
		'unit_pool_refused_type'        => 'error',
		'role_type_refused'             => 'error',
		'role_dates_invalid'            => 'error',
		'role_roles_missing'            => 'error',
		'offering_added'                => 'success',
		'offering_exists'               => 'info',
		'offering_saved'                => 'success',
		'offering_closed'               => 'success',
		'offering_reopened'             => 'success',
		'offering_archived'             => 'success',
		'offering_has_learners'         => 'error',
		'offering_not_open'             => 'error',
		'offering_cohort_course'        => 'error',
		'offering_dates_invalid'        => 'error',
		'offering_archived_exists'      => 'error',
		'offering_learners_added'       => 'success',
		'offering_learners_withdrawn'   => 'success',
		'cohort_members_joined'         => 'success',
		'cohort_members_left'           => 'success',
		'registration_form_default'     => 'error',
		'cohort_unit_archived'          => 'error',
		'unit_parent_archived'          => 'error',
		'object_archived'               => 'success',
		'object_restored'               => 'success',
		'object_deleted'                => 'success',
		'object_trashed'                => 'success',
		'course_archived'               => 'success',
		'course_unarchived'             => 'success',
		'courses_archived'              => 'success',
		'courses_unarchived'            => 'success',
		'lesson_archived'               => 'success',
		'lesson_unarchived'             => 'success',
		'course_archive_trashed'        => 'error',
		'assignment_copied'             => 'success',
		'h5p_content_copied'            => 'success',
		'h5p_package_imported'          => 'success',
		'h5p_bad_file'                  => 'error',
		'h5p_hub_registered'            => 'success',
		'h5p_hub_refreshed'             => 'success',
		'h5p_hub_failed'                => 'error',
		'h5p_type_installed'            => 'success',
		'h5p_library_restricted'        => 'success',
		'h5p_library_allowed'           => 'success',
		'h5p_imported'                  => 'success',
		'h5p_import_counted'            => 'success',
		'h5p_quiz_set_installed'        => 'success',
		'h5p_quiz_set_failed'           => 'error',
		'h5p_quiz_set_checksum'         => 'error',
		'quiz_report_closed'            => 'success',
		'quiz_report_reopened'          => 'success',
		'answer_corrected'              => 'success',
		'correction_reason'             => 'error',
		'correction_points'             => 'error',
		'correction_mode'               => 'error',
		'correction_not_submitted'      => 'error',
		'correction_answer'             => 'error',
		'answers_corrected'             => 'success',
		'answers_unchanged'             => 'info',
		'attempt_allowed'               => 'success',
		'attempt_already_allowed'       => 'info',
		'bulk_archived'                 => 'success',
		'bulk_restored'                 => 'success',
		'bulk_deleted'                  => 'success',
		'bulk_trashed'                  => 'success',
		'org_delete_started'            => 'success',
		'org_delete_too_many'           => 'error',
		'org_delete_blocked'            => 'error',
		'org_not_archived'              => 'error',
		'org_deletion_in_progress'      => 'error',
		'org_partly_deleted'            => 'error',
		'member_units_saved'            => 'success',
		'structure_settings_saved'      => 'success',
		'multi_unit_in_use'             => 'error',
		'multi_org_in_use'              => 'error',
		'placement_unit'                => 'error',
		'placement_max'                 => 'error',
		'placement_seats'               => 'error',
		'placement_off'                 => 'error',
		'switch_not_available'          => 'error',
		'unit_type_saved'               => 'success',
		'types_saved'                   => 'success',
		'types_converted'               => 'success',
		'levels_converted'              => 'success',
		'unit_type_invalid'             => 'error',
		'unit_type_children'            => 'error',
		'types_flags_in_use'            => 'error',
		'types_rule_in_use'             => 'error',
		'types_in_use'                  => 'error',
		'template_map_invalid'          => 'error',
		'types_mode'                    => 'error',
		'types_invalid'                 => 'error',
		'types_not_chain'               => 'error',
		'template_sections_invalid'     => 'error',
		'types_word_invalid'            => 'error',
		'role_assignments_revoked'      => 'success',
		'seat_pools_cleared'            => 'success',
		'w2_saved'                      => 'success',
		'w2_bulk_updated'               => 'success',
		'cs_learners_added'             => 'success',
		'cs_learners_removed'           => 'success',
		'cs_import_started'             => 'success',
		'cs_import_nobody'              => 'error',
		'cs_import_bad_file'            => 'error',
		'cs_item_completed'             => 'success',
		'cs_item_completed_course'      => 'success',
		'cs_item_uncompleted'           => 'success',
		'cs_item_unchanged'             => 'info',
		'cs_course_marked'              => 'success',
		'cs_course_marked_completed'    => 'success',
		'cl_requests_approved'          => 'success',
		'cl_requests_rejected'          => 'success',
		'qx_import_bad_file'            => 'error',
		'qx_import_empty'               => 'error',
		'qx_import_expired'             => 'warning',
		'qx_import_nothing'             => 'warning',
		'qx_import_done'                => 'success',
		'qx_import_undone'              => 'success',
	);

	public static function exists( string $key ): bool {
		return '' !== $key && ( isset( self::KEYS[ $key ] ) || null !== ErrorCode::tryFrom( $key ) );
	}

	public static function in_mode( array $reasons, bool $type_mode ): array {
		if ( ! $type_mode ) {
			return $reasons;
		}
		$typed = array(
			'unit_pool_refused'  => 'unit_pool_refused_type',
			'role_level_refused' => 'role_type_refused',
		);
		foreach ( $reasons as $reason => $key ) {
			if ( is_string( $key ) && isset( $typed[ $key ] ) ) {
				$reasons[ $reason ] = $typed[ $key ];
			}
		}
		return $reasons;
	}

	public static function get( string $key, array $counts = array() ): ?array {
		if ( self::PROVIDER_MESSAGE === $key ) {
			$held = get_current_user_id() > 0 ? get_transient( self::provider_key( get_current_user_id() ) ) : false;
			return array(
				'type'    => 'error',
				'message' => is_array( $held ) && is_string( $held['message'] ?? null ) && '' !== $held['message'] ? $held['message'] : ErrorCode::PROVIDER_FAILED->message(),
				'url'     => is_array( $held ) && is_string( $held['url'] ?? null ) ? $held['url'] : '',
			);
		}
		$error = ErrorCode::tryFrom( $key );
		if ( null !== $error ) {
			return array(
				'type'    => 'error',
				'message' => $error->message(),
			);
		}
		if ( ! isset( self::KEYS[ $key ] ) ) {
			return null;
		}
		$n       = array_map( 'intval', array_pad( array_values( $counts ), 3, 0 ) );
		$message = self::fixed( $key ) ?? self::counted( $key, $n );
		return array(
			'type'    => in_array( $key, self::BULK_KEYS, true ) ? self::bulk_type( $n ) : self::KEYS[ $key ],
			'message' => $message,
		);
	}

	private static function bulk_type( array $n ): string {
		if ( $n[1] + $n[2] <= 0 ) {
			return 'success';
		}
		return $n[0] > 0 ? 'warning' : 'error';
	}

	private static function fixed( string $key ): ?string {
		return match ( $key ) {
			'org_saved' => __( 'Organisation saved.', 'rooster-lms' ),
			'member_added' => __( 'Member added.', 'rooster-lms' ),
			'member_saved' => __( 'Member roles saved.', 'rooster-lms' ),
			'member_unchanged' => __( 'Nothing changed: the member already had those roles.', 'rooster-lms' ),
			'member_removed' => __( 'Member removed. Their courses in this organisation were revoked; their progress is kept.', 'rooster-lms' ),
			'catalogue_saved' => __( 'Catalogue saved.', 'rooster-lms' ),
			'grant_added' => __( 'Course assigned.', 'rooster-lms' ),
			'cs_import_bad_file' => __( 'Nothing was imported: choose a CSV or Excel file (.csv, .xlsx) of up to 2 MB.', 'rooster-lms' ),
			'cs_item_completed' => __( 'The lesson is marked as completed.', 'rooster-lms' ),
			'cs_item_completed_course' => __( 'The lesson is marked as completed, and the course is completed too.', 'rooster-lms' ),
			'cs_item_uncompleted' => __( 'The lesson is marked as not completed.', 'rooster-lms' ),
			'cs_item_unchanged' => __( 'Nothing changed: the lesson already had that status.', 'rooster-lms' ),
			'qx_import_bad_file' => __( 'Nothing was imported: choose the Excel file (.xlsx, up to 10 MB) of "Excel: a sheet per quiz".', 'rooster-lms' ),
			'qx_import_empty' => __( 'Nothing was imported: no sheet of the file has the columns of "Excel: a sheet per quiz" (Quiz ID, Question ID, Type, Question).', 'rooster-lms' ),
			'qx_import_expired' => __( 'Nothing was imported: the preview has expired or was applied already. Upload the file again.', 'rooster-lms' ),
			'qx_import_nothing' => __( 'There is no import to undo.', 'rooster-lms' ),
			'grant_unchanged' => __( 'Nothing changed: the course was already assigned.', 'rooster-lms' ),
			'grant_revoked' => __( 'Course revoked. The learner\'s progress is kept.', 'rooster-lms' ),
			'user_not_found' => __( 'No user matches that ID or e-mail address.', 'rooster-lms' ),
			'categories_rebuild_queued' => __( 'The category rebuild is queued. It runs in the background; the counts and the tree are updated when it finishes.', 'rooster-lms' ),
			'categories_remirror_queued' => __( 'Copying the category tree and filings to every translation is queued. It runs in the background.', 'rooster-lms' ),
			'categories_checked' => __( 'The mirror check is done. Its counts are shown under Maintenance.', 'rooster-lms' ),
			'categories_counts_checked' => __( 'The counts check is done. Its result is shown under Maintenance.', 'rooster-lms' ),
			'categories_repaired' => __( 'The categories were rebuilt and every count is correct now.', 'rooster-lms' ),
			'categories_repair_differs' => __( 'The categories were rebuilt, but some counts still differ. They are listed under Maintenance.', 'rooster-lms' ),
			'categories_repair_queued' => __( 'The rebuild did not finish in time and continues in the background. Check the counts again when it is done.', 'rooster-lms' ),
			'category_parent_kept' => __( 'The parent of this category was kept: the change would have conflicted with the category tree of another language. The term\'s parent was put back.', 'rooster-lms' ),
			'settings_purge_cache' => __( 'Clear your page cache so visitors stop seeing cached course lists.', 'rooster-lms' ),
			'nothing_changed' => __( 'Nothing changed.', 'rooster-lms' ),
			'w2_saved' => __( 'Saved.', 'rooster-lms' ),
			'job_role_added' => __( 'Job role added.', 'rooster-lms' ),
			'job_role_saved' => __( 'Job role saved.', 'rooster-lms' ),
			'job_role_archived' => __( 'Job role archived. Members keep it; it is no longer offered in lists.', 'rooster-lms' ),
			'job_role_deleted' => __( 'Job role deleted.', 'rooster-lms' ),
			'job_roles_ordered' => __( 'Order saved.', 'rooster-lms' ),
			'audience_added' => __( 'Audience added.', 'rooster-lms' ),
			'audience_saved' => __( 'Audience saved.', 'rooster-lms' ),
			'audience_deleted' => __( 'Audience deleted.', 'rooster-lms' ),
			'template_added' => __( 'Access template added.', 'rooster-lms' ),
			'template_saved' => __( 'Access template saved.', 'rooster-lms' ),
			'template_deleted' => __( 'Access template deleted.', 'rooster-lms' ),
			'branding_saved' => __( 'Branding saved.', 'rooster-lms' ),
			'signatures_saved' => __( 'Signatures saved.', 'rooster-lms' ),
			'location_added' => __( 'Location added.', 'rooster-lms' ),
			'location_saved' => __( 'Locations saved.', 'rooster-lms' ),
			'registration_saved' => __( 'Registration fields saved.', 'rooster-lms' ),
			'org_settings_saved' => __( 'Organisation settings saved.', 'rooster-lms' ),
			'org_tab_saved' => __( 'Saved.', 'rooster-lms' ),
			'bulk_started' => __( 'The run has started. It continues in the background; this page shows its progress.', 'rooster-lms' ),
			'import_started' => __( 'The migration has started. It continues in the background: you can leave this page, which shows its progress.', 'rooster-lms' ),
			'undo_started' => __( 'Undoing the import has started. It continues in the background; this page shows its progress.', 'rooster-lms' ),
			'undo_not_confirmed' => __( 'Nothing was undone: type the run number exactly as shown to confirm.', 'rooster-lms' ),
			'run_paused' => __( 'The run will pause after its current batch.', 'rooster-lms' ),
			'run_resumed' => __( 'The run continues.', 'rooster-lms' ),
			'run_cancelled' => __( 'The run will stop after its current batch.', 'rooster-lms' ),
			'audiences_need_confirmation' => __( 'The audiences were not saved: the change removes many course assignments. Review the counts in the course box, tick the confirmation and save again.', 'rooster-lms' ),
			'prerequisite_cycle' => __( 'Nothing was saved: a required course already requires this course, directly or through other courses. Prerequisites cannot form a circle.', 'rooster-lms' ),
			'prerequisite_self' => __( 'Nothing was saved: a course cannot require itself.', 'rooster-lms' ),
			'prerequisite_not_found' => __( 'Nothing was saved: a required course no longer exists.', 'rooster-lms' ),
			'prerequisite_too_many' => __( 'Nothing was saved: a course can require at most 50 courses.', 'rooster-lms' ),
			'unlock_days_invalid' => __( 'Nothing was saved: "days after enrolment" needs a number of days from 0 to 65,535.', 'rooster-lms' ),
			'unlock_at_invalid' => __( 'Nothing was saved: "on a date" needs a valid date and time.', 'rooster-lms' ),
			'certificate_template_invalid' => __( 'Nothing was saved: the chosen certificate template does not exist.', 'rooster-lms' ),
			'quiz_settings_invalid' => __( 'The quiz settings were not saved: the pass mark is 0 to 100, attempts at least 1 and the time limit 1 to 1,440 minutes.', 'rooster-lms' ),
			'staff_role_invalid' => __( 'Nothing was saved: choose a role for the staff member.', 'rooster-lms' ),
			'regrade_previewed' => __( 'The preview is ready. Check the changes below, then apply them.', 'rooster-lms' ),
			'regrade_preview_queued' => __( 'The preview runs in the background; this page shows its progress.', 'rooster-lms' ),
			'regrade_nothing' => __( 'No answers need a regrade: every answer was graded with the current version of its question.', 'rooster-lms' ),
			'regrade_apply_started' => __( 'The regrade is being applied in the background; this page shows its progress.', 'rooster-lms' ),
			'attempt_graded' => __( 'Grades saved. The attempt is fully graded.', 'rooster-lms' ),
			'attempt_grade_saved' => __( 'Grades saved. Some answers still need a grade.', 'rooster-lms' ),
			'grade_points_invalid' => __( 'The grades were not saved: give each answer points from 0 to the question\'s points.', 'rooster-lms' ),
			'grade_feedback_invalid' => __( 'The grades were not saved: the feedback is too long.', 'rooster-lms' ),
			'certificate_revoked' => __( 'Certificate revoked. Verification by its code now shows it as revoked.', 'rooster-lms' ),
			'certificate_restored' => __( 'Certificate restored.', 'rooster-lms' ),
			'certificates_backfill_started' => __( 'Issuing the missing certificates has started. It continues in the background; this page shows its progress.', 'rooster-lms' ),
			'reeval_previewed' => __( 'The preview is ready. Check the attempts below, then apply the re-evaluation.', 'rooster-lms' ),
			'reeval_preview_queued' => __( 'The preview runs in the background; this page shows its progress.', 'rooster-lms' ),
			'reeval_nothing' => __( 'Nothing to re-evaluate: every earlier result already agrees with the current rules of the quiz.', 'rooster-lms' ),
			'reeval_apply_started' => __( 'The re-evaluation is being applied in the background; this page shows its progress.', 'rooster-lms' ),
			'curriculum_stale' => __( 'The curriculum was changed in the curriculum builder; your changes to its order in this box were not saved.', 'rooster-lms' ),
			'quiz_keys_missing' => __( 'The quiz mode was not changed: a graded or practice quiz needs a correct answer in every question. Mark the correct answers, save, then change the mode.', 'rooster-lms' ),
			'policy_bad_value' => __( 'Nothing was saved: a value is not valid. Times per question are 5 to 3,600 seconds, attempts 0 (unlimited) to 65,535, dates real dates and times, and a window in days needs its last day.', 'rooster-lms' ),
			'policy_window_order' => __( 'Nothing was saved: the exam window must close after it opens.', 'rooster-lms' ),
			'policy_needs_sequential' => __( 'Nothing was saved: showing the correct answer after each question needs one question at a time.', 'rooster-lms' ),
			'cohort_added' => __( 'Cohort added. Put learners in it from its page.', 'rooster-lms' ),
			'cohort_archived' => __( 'Cohort archived. New attempts no longer use it; its learners keep their history.', 'rooster-lms' ),
			'cohort_dates_invalid' => __( 'Nothing was saved: the class needs a start and an end, and the end must come after the start.', 'rooster-lms' ),
			'cohort_name_invalid' => __( 'Nothing was saved: give the cohort a name.', 'rooster-lms' ),
			'accommodation_saved' => __( 'Accommodations saved. They apply to attempts started from now on.', 'rooster-lms' ),
			'feedback_form_saved' => __( 'Feedback form saved.', 'rooster-lms' ),
			'feedback_not_a_survey' => __( 'Nothing was saved: a feedback form must be a quiz in survey mode.', 'rooster-lms' ),
			'feedback_scope_invalid' => __( 'Nothing was saved: choose where the form is asked (the end of each chapter, the end of the course, or both; the ends of subcategories and of the whole category need a course category).', 'rooster-lms' ),
			'feedback_category_invalid' => __( 'Nothing was saved: choose a course category or a course, not both, and a category of courses.', 'rooster-lms' ),
			'feedback_wizard_nothing' => __( 'Nothing was set up: choose a questionnaire for at least one level.', 'rooster-lms' ),
			'feedback_privacy_locked' => __( 'Nothing was saved: learners answered this form as confidential; it cannot become attributed. Attach a new form instead.', 'rooster-lms' ),
			'feedback_unit_locked' => __( 'Nothing was saved: learners answered this form; its questionnaire cannot be replaced. Archive it and attach a new form instead.', 'rooster-lms' ),
			'release_queued' => __( 'The release runs in the background; this page shows its progress.', 'rooster-lms' ),
			'release_nothing' => __( 'Nothing to release: no results of this quiz are waiting in this scope.', 'rooster-lms' ),
			'account_page_created' => __( 'The account page was created and chosen as "My account page". Add it to your menu, or use the Account menu block or widget in your header.', 'rooster-lms' ),
			'account_page_exists' => __( 'An account page is already chosen. Choose "None" first to create a new one.', 'rooster-lms' ),
			'verify_page_created' => __( 'The verification page was created and chosen: every certificate now links to it. Add it to your menu or footer if you like.', 'rooster-lms' ),
			'verify_page_exists'  => __( 'A verification page is already chosen; it was kept.', 'rooster-lms' ),
			'live_session_created' => __( 'Live session created.', 'rooster-lms' ),
			'live_session_saved' => __( 'Live session saved.', 'rooster-lms' ),
			'live_session_cancelled' => __( 'Live session cancelled. It stays listed as cancelled; its meeting was removed.', 'rooster-lms' ),
			'live_occurrence_cancelled' => __( 'This date was cancelled. The other dates of the series stay.', 'rooster-lms' ),
			'live_session_trashed' => __( 'Live session moved to the trash.', 'rooster-lms' ),
			'live_settings_saved' => __( 'Live session settings saved.', 'rooster-lms' ),
			'live_inv_settings_saved' => __( 'Invitation defaults saved.', 'rooster-lms' ),
			'invitation_stopped' => __( 'Invitation stopped. Nothing more is sent and its links stop working.', 'rooster-lms' ),
			'live_invalid_title' => __( 'Give the session a title.', 'rooster-lms' ),
			'live_invalid_time' => __( 'Check the date, time, time zone and duration: one of them is not valid.', 'rooster-lms' ),
			'live_invalid_recurrence' => __( 'Check the repeat settings: this rule is not possible (for example, an end date before the start).', 'rooster-lms' ),
			'live_invalid_link' => __( 'Paste a meeting link that starts with https:// (no user name or password in it).', 'rooster-lms' ),
			'live_invalid_placement' => __( 'Choose where the session goes: a course you can edit and, for an activity, one of its lessons.', 'rooster-lms' ),
			'live_invalid_provider' => __( 'This meeting provider cannot be used now.', 'rooster-lms' ),
			'live_invalid_orgs' => __( 'One of the chosen organisations does not exist any more.', 'rooster-lms' ),
			'live_invalid_certificate' => __( 'Check the certificate of attendance: choose an attendance template, and use the series rule only for a series with an end (a number of times or an end date) and a share from 1 to 100.', 'rooster-lms' ),
			'live_certificates_queued' => __( 'The certificates of attendance are being issued in the background; this screen shows the progress.', 'rooster-lms' ),
			'live_no_host_link' => __( 'This session has no host link now. For Zoom, check that Zoom is connected in Rooster LMS → Live sessions → Settings.', 'rooster-lms' ),
			'live_eroom_owned' => __( 'Nothing was saved: this meeting belongs to eRoom. Change its date, time, repeats and passcode in eRoom.', 'rooster-lms' ),
			'live_session_resynced' => __( 'The session was sent to its meeting provider again.', 'rooster-lms' ),
			'live_provider_message' => ErrorCode::PROVIDER_FAILED->message(),
			'object_archived' => __( 'Archived.', 'rooster-lms' ),
			'object_restored' => __( 'Restored.', 'rooster-lms' ),
			'object_deleted' => __( 'Deleted.', 'rooster-lms' ),
			'object_trashed' => __( 'Moved to the Trash.', 'rooster-lms' ),
			'course_archived' => __( 'Course archived: it has left the catalogue, search and the shop and takes no new learners. Its learners keep it, read only, with their progress, certificates and grades.', 'rooster-lms' ),
			'course_unarchived' => __( 'Course unarchived: it is back in the catalogue and open to learners as before.', 'rooster-lms' ),
			'lesson_archived' => __( 'Lesson archived: it has left every course it was in and no longer counts towards progress. Learners keep their records of it.', 'rooster-lms' ),
			'lesson_unarchived' => __( 'Lesson unarchived: it is back in its courses and counts again.', 'rooster-lms' ),
			'course_archive_trashed' => __( 'It is in the trash and cannot be archived: restore it first.', 'rooster-lms' ),
			'assignment_copied' => __( 'Copied as a draft assignment with the same settings. It is in no course yet.', 'rooster-lms' ),
			'h5p_content_copied' => __( 'Copied. The copy is used nowhere yet.', 'rooster-lms' ),
			'h5p_package_imported' => __( 'The package was imported as a new content (its content types installed when missing).', 'rooster-lms' ),
			'h5p_bad_file' => __( 'Nothing was imported: choose a .h5p package no larger than the upload limit, and one the engine can read.', 'rooster-lms' ),
			'h5p_hub_registered' => __( 'Registered with the H5P Hub. Refresh the list to see the content types it offers.', 'rooster-lms' ),
			'h5p_hub_refreshed' => __( 'The list of content types was refreshed from the H5P Hub.', 'rooster-lms' ),
			'h5p_hub_failed' => __( 'The H5P Hub could not be reached. Please try again later.', 'rooster-lms' ),
			'h5p_type_installed' => __( 'The content type was installed or updated.', 'rooster-lms' ),
			'h5p_library_restricted' => __( 'Restricted: only administrators may use this content type for new contents.', 'rooster-lms' ),
			'h5p_library_allowed' => __( 'Allowed: everyone who edits lessons may use this content type.', 'rooster-lms' ),
			'h5p_imported' => __( 'Imported from the H5P plugin: its new contents, resume data and results are in, and its lesson shortcodes are Rooster blocks. The counts above show what is left.', 'rooster-lms' ),
			'h5p_import_counted' => __( 'Counted only: nothing was imported. The counts above show what an import would bring over.', 'rooster-lms' ),
			'h5p_quiz_set_installed' => __( 'The quiz set is installed: its question types are in the Designer\'s "Interactive (H5P)" menu.', 'rooster-lms' ),
			'h5p_quiz_set_failed' => __( 'The quiz set could not be downloaded from rooster.systems. Try again later, or download the file yourself and run `wp rooster-lms h5p install <file> --only-libraries`.', 'rooster-lms' ),
			'h5p_quiz_set_checksum' => __( 'The downloaded file does not match the fingerprint built into Rooster LMS, so nothing was installed. Try again later; if it keeps happening, update Rooster LMS.', 'rooster-lms' ),
			'quiz_report_closed' => __( 'The report was closed.', 'rooster-lms' ),
			'quiz_report_reopened' => __( 'The report was reopened.', 'rooster-lms' ),
			'answer_corrected' => __( 'The answer was corrected and the attempt\'s score and result recomputed.', 'rooster-lms' ),
			'correction_reason' => __( 'Nothing was saved: a manual verdict needs a short reason (at most 500 characters).', 'rooster-lms' ),
			'correction_points' => __( 'Nothing was saved: choose a verdict and give points from 0 to the question\'s points.', 'rooster-lms' ),
			'correction_mode' => __( 'Nothing was saved: an essay or a rating is corrected with a manual verdict and points.', 'rooster-lms' ),
			'correction_not_submitted' => __( 'Nothing was saved: only a submitted or graded attempt of a graded quiz can be corrected.', 'rooster-lms' ),
			'correction_answer' => __( 'Nothing was saved: the answer names an option the question does not have, or a text is too long.', 'rooster-lms' ),
			'answers_corrected' => __( 'The changed answers were corrected and the attempt\'s score and result recomputed.', 'rooster-lms' ),
			'answers_unchanged' => __( 'No answer was changed, so nothing was saved.', 'rooster-lms' ),
			'attempt_allowed' => __( 'The learner may take this quiz once more.', 'rooster-lms' ),
			'attempt_already_allowed' => __( 'The learner may already take this quiz once more.', 'rooster-lms' ),
			'org_delete_blocked' => __( 'The organisation was not deleted: something listed on the confirmation screen still prevents it.', 'rooster-lms' ),
			'org_not_archived' => __( 'Only an archived organisation can be restored or deleted permanently. Archive it first.', 'rooster-lms' ),
			'org_deletion_in_progress' => __( 'This organisation is being deleted: it cannot be changed any more.', 'rooster-lms' ),
			'org_partly_deleted' => __( 'Nothing was saved: an earlier attempt to delete this organisation already removed some of its data. Confirm the change of its status when you are asked, or restore it from its row in the Archived list.', 'rooster-lms' ),
			'account_connected' => __( 'Your Rooster account is connected.', 'rooster-lms' ),
			'account_disconnected' => __( 'Your Rooster account is disconnected. Nothing is sent to rooster.systems any more.', 'rooster-lms' ),
			'demo_installed' => __( 'The demo course is ready. Open it from the demo card below.', 'rooster-lms' ),
			'demo_installed_partly' => __( 'The demo course is ready, without its interactive (H5P) parts: the H5P engine or its content types are not available on this site.', 'rooster-lms' ),
			'demo_exists' => __( 'The demo course is installed already.', 'rooster-lms' ),
			'demo_failed' => __( 'The demo course could not be installed completely. Remove it and try again.', 'rooster-lms' ),
			'demo_removed' => __( 'The demo course and everything it made are removed.', 'rooster-lms' ),
			'account_refreshed' => __( 'The credits balance was read again.', 'rooster-lms' ),
			'account_bad_key' => __( 'That does not look like an account key: paste it again, without spaces.', 'rooster-lms' ),
			'account_bad_hub' => __( 'The Hub URL must be an https:// address.', 'rooster-lms' ),
			'account_refused' => __( 'rooster.systems did not accept this account key. Nothing was saved.', 'rooster-lms' ),
			'account_unreachable' => __( 'Could not reach rooster.systems just now. Nothing was changed; try again shortly.', 'rooster-lms' ),
			'signup_started' => __( 'Check your inbox: rooster.systems sent you a confirmation link. Your trial starts when you confirm, and this site connects by itself.', 'rooster-lms' ),
			'signup_invalid_email' => __( 'Enter a valid e-mail address to start the trial.', 'rooster-lms' ),
			'signup_missing_fields' => __( 'Enter your first name, surname and company to start the trial.', 'rooster-lms' ),
			'signup_rate_limited' => __( 'Too many signup attempts: try again in an hour.', 'rooster-lms' ),
			'signup_closed' => \RoosterLMS\Admin\Home\TrialCard::closed_sentence(),
			'signup_unreachable' => __( 'Could not reach rooster.systems just now. Nothing was sent; try again shortly.', 'rooster-lms' ),
			'signup_failed' => __( 'The trial could not be started. Try again, or paste an account key below.', 'rooster-lms' ),
			'signup_pending' => __( 'Not confirmed yet: open the link in the e-mail from rooster.systems.', 'rooster-lms' ),
			'signup_pending_approval' => __( 'Waiting for the approval of the account this site belongs to.', 'rooster-lms' ),
			'signup_connected' => __( 'Connected: your Rooster LMS Pro trial has started. Download Rooster LMS Pro from your Rooster account (the link is below), then upload it under Plugins → Add New Plugin → Upload Plugin.', 'rooster-lms' ),
			'signup_pair_failed' => __( 'Your account is ready, but connecting this site did not complete. Press "Check now" again in a minute.', 'rooster-lms' ),
			'signup_expired' => __( 'The trial signup ended: it expired, was already used or is unknown. Start the trial again, or paste your account key below.', 'rooster-lms' ),
			'signup_rejected' => __( 'The manager of the account this site belongs to did not approve the request. Ask them for an account key and paste it below.', 'rooster-lms' ),
			'signup_mismatch' => __( 'This signup was started from another site. Start the trial again from here.', 'rooster-lms' ),
			'signup_cancelled' => __( 'The trial signup was cancelled.', 'rooster-lms' ),
			'course_links_refused' => __( 'Some course links were not saved: you can link this course only to courses you may edit (an earlier edition, the next course or a related course). Ask an administrator to link the others.', 'rooster-lms' ),
			'unit_added' => __( 'Unit added.', 'rooster-lms' ),
			'unit_saved' => __( 'Structure saved.', 'rooster-lms' ),
			'unit_moved' => __( 'Unit moved.', 'rooster-lms' ),
			'unit_pool_saved' => __( 'Seat pool saved.', 'rooster-lms' ),
			'levels_saved' => __( 'Levels saved.', 'rooster-lms' ),
			'template_applied' => __( 'Template applied.', 'rooster-lms' ),
			'role_assigned' => __( 'Role given.', 'rooster-lms' ),
			'role_revoked' => __( 'Role revoked.', 'rooster-lms' ),
			'unit_has_children' => __( 'Nothing was archived: archive or move the units below it first.', 'rooster-lms' ),
			'unit_too_deep' => __( 'Nothing was saved: a unit would be deeper than the levels of the structure allow.', 'rooster-lms' ),
			'unit_cycle' => __( 'Nothing was moved: a unit cannot move below itself.', 'rooster-lms' ),
			'unit_pool_refused' => __( 'Nothing was saved: units of this level have no seat pool. Allow it in the Levels panel first.', 'rooster-lms' ),
			'unit_pool_nested' => __( 'Nothing was saved: a seat pool cannot have more seats than the seat pool above it, or fewer than a seat pool below it.', 'rooster-lms' ),
			'unit_pool_full' => __( 'Nothing was moved: its learners do not fit in a seat pool of its new place.', 'rooster-lms' ),
			'levels_invalid' => __( 'Nothing was saved: every level needs a singular and a plural label of 1 to 60 characters, from the organisation down without gaps.', 'rooster-lms' ),
			'levels_in_use' => __( 'Nothing was saved: units would keep members, seat pools or managers that their level would no longer allow. Move or remove them first, or keep what the level allows.', 'rooster-lms' ),
			'member_units_saved' => __( 'The member\'s units were saved.', 'rooster-lms' ),
			'structure_settings_saved' => __( 'Structure settings saved.', 'rooster-lms' ),
			'placement_unit' => __( 'Nothing was saved: a unit chosen does not take members or is not an active unit of this organisation.', 'rooster-lms' ),
			/* translators: %s: the most units a member can belong to. */
			'placement_max' => sprintf( __( 'Nothing was saved: a member can belong to at most %s units.', 'rooster-lms' ), number_format_i18n( \RoosterLMS\Orgs\PlacementService::MAX ) ),
			'placement_seats' => __( 'Nothing was saved: the seat pool of a unit chosen is full.', 'rooster-lms' ),
			'placement_off' => __( 'Nothing was saved: this organisation places each member at one unit. Switch on "Members can be placed at several units" on the Structure tab first.', 'rooster-lms' ),
			'switch_not_available' => __( 'This setting cannot be switched yet.', 'rooster-lms' ),
			'unit_type_saved' => __( 'Type saved.', 'rooster-lms' ),
			'types_saved' => __( 'Types saved.', 'rooster-lms' ),
			'types_converted' => __( 'This organisation uses unit types now: each level became a type with the same words and flags.', 'rooster-lms' ),
			'levels_converted' => __( 'This organisation uses levels again.', 'rooster-lms' ),
			'unit_type_invalid' => __( 'Nothing was saved: this type is not allowed here (the type above does not contain it), or the organisation has no such type.', 'rooster-lms' ),
			'unit_type_children' => __( 'Nothing was saved: the units below it have types that the new type may not contain.', 'rooster-lms' ),
			'types_flags_in_use' => __( 'Nothing was saved: units would keep members, seat pools or managers that their type would no longer allow. Move or remove them first, or keep what the type allows.', 'rooster-lms' ),
			'types_rule_in_use' => __( 'Nothing was saved: units sit where the changed types no longer allow them (a type no longer contains theirs, or no longer sits at the top). Move them first.', 'rooster-lms' ),
			'types_in_use' => __( 'Nothing was saved: a type you removed still has units. Archive or move them first.', 'rooster-lms' ),
			'template_map_invalid' => __( 'Nothing was applied: some units do not fit the template as mapped. Choose a type for each of them.', 'rooster-lms' ),
			'types_mode' => __( 'Nothing was saved: this organisation uses unit types. Change them in the Types panel.', 'rooster-lms' ),
			'types_invalid' => __( 'Nothing was saved: every type needs a singular and a plural of 1 to 60 characters, and at least one type must sit at the top.', 'rooster-lms' ),
			'types_not_chain' => __( 'Nothing was changed: the types do not form one chain, so they cannot become levels.', 'rooster-lms' ),
			'template_sections_invalid' => __( 'Nothing was applied: the template\'s sections are not valid.', 'rooster-lms' ),
			'types_word_invalid' => __( 'Nothing was saved: a word needs a singular and a plural of 1 to 60 characters.', 'rooster-lms' ),
			'role_level_refused' => __( 'Nothing was saved: units of this level have no managers of their own. Allow them in the Levels panel first.', 'rooster-lms' ),
			'unit_pool_refused_type' => __( 'Nothing was saved: units of this type have no seat pool. Allow it in the Types panel first.', 'rooster-lms' ),
			'role_type_refused' => __( 'Nothing was saved: units of this type have no managers of their own. Allow them in the Types panel first.', 'rooster-lms' ),
			'role_dates_invalid' => __( 'Nothing was saved: the days are not valid, or the last day is before the first.', 'rooster-lms' ),
			'role_roles_missing' => __( 'Nothing was saved: choose at least one role (manager, instructor or reporter).', 'rooster-lms' ),
			'offering_added' => __( 'Offering opened. Add its learners from its page.', 'rooster-lms' ),
			'offering_exists' => __( 'This course already has an offering for that cohort and period: here it is.', 'rooster-lms' ),
			'offering_saved' => __( 'Offering saved.', 'rooster-lms' ),
			'offering_closed' => __( 'Offering closed: its learners keep it read only.', 'rooster-lms' ),
			'offering_reopened' => __( 'Offering open again: its learners can carry on.', 'rooster-lms' ),
			'offering_archived' => __( 'Offering archived.', 'rooster-lms' ),
			'offering_not_open' => __( 'This offering is closed: open it again to add learners.', 'rooster-lms' ),
			'offering_cohort_course' => __( 'That cohort is an intake of another course.', 'rooster-lms' ),
			'offering_dates_invalid' => __( 'Check the dates: the end must come after the start.', 'rooster-lms' ),
			'offering_archived_exists' => __( 'The offering of this course for that cohort is archived and takes no learners any more: choose another cohort to run the course again.', 'rooster-lms' ),
			'registration_form_default' => __( 'The default registration form cannot be archived or deleted.', 'rooster-lms' ),
			'cohort_unit_archived' => __( 'Nothing was restored: the cohort\'s part of the organisation is archived. Restore that first.', 'rooster-lms' ),
			'unit_parent_archived' => __( 'Nothing was restored: the unit above it is archived. Restore that one first.', 'rooster-lms' ),
			default => null,
		};
	}

	private static function counted( string $key, array $n ): string {
		$num = static fn( int $i ): string => number_format_i18n( $n[ $i ] );
		switch ( $key ) {
			case 'change_applied':
				/* translators: %s: number of learners. */
				$learners = sprintf( _n( '%s learner updated', '%s learners updated', $n[0], 'rooster-lms' ), $num( 0 ) );
				/* translators: %s: number of course assignments. */
				$added = sprintf( _n( '%s course assignment added', '%s course assignments added', $n[1], 'rooster-lms' ), $num( 1 ) );
				/* translators: %s: number of course assignments. */
				$removed = sprintf( _n( '%s course assignment removed', '%s course assignments removed', $n[2], 'rooster-lms' ), $num( 2 ) );
				/* translators: 1: learners updated, 2: course assignments added, 3: course assignments removed (each with its number). */
				return sprintf( __( 'Saved: %1$s, %2$s, %3$s.', 'rooster-lms' ), $learners, $added, $removed );
			case 'change_queued':
				/* translators: %s: number of learners. */
				return sprintf( _n( 'Saved. The course assignments of %s learner are updated in the background.', 'Saved. The course assignments of %s learners are updated in the background.', $n[0], 'rooster-lms' ), $num( 0 ) );
			case 'rules_saved':
				/* translators: %s: number of rules. */
				$added = sprintf( _n( '%s rule added', '%s rules added', $n[0], 'rooster-lms' ), $num( 0 ) );
				/* translators: %s: number of rules. */
				$removed = sprintf( _n( '%s rule removed', '%s rules removed', $n[1], 'rooster-lms' ), $num( 1 ) );
				/* translators: 1: rules added, 2: rules removed (each with its number). */
				return sprintf( __( 'Access template saved: %1$s, %2$s.', 'rooster-lms' ), $added, $removed );
			case 'courses_archived':
				/* translators: %s: number of courses. */
				return sprintf( _n( '%s course archived: it has left the catalogue and takes no new learners; its learners keep it, read only.', '%s courses archived: they have left the catalogue and take no new learners; their learners keep them, read only.', $n[0], 'rooster-lms' ), $num( 0 ) );
			case 'courses_unarchived':
				/* translators: %s: number of courses. */
				return sprintf( _n( '%s course unarchived: it is back in the catalogue and open to learners as before.', '%s courses unarchived: they are back in the catalogue and open to learners as before.', $n[0], 'rooster-lms' ), $num( 0 ) );
			case 'location_archived':
				/* translators: %s: number of members. */
				return sprintf( _n( 'Location archived. It was cleared from %s member.', 'Location archived. It was cleared from %s members.', $n[0], 'rooster-lms' ), $num( 0 ) );
			case 'feedback_wizard_done':
				/* translators: %s: number of questionnaires. */
				$attached = sprintf( _n( '%s questionnaire attached', '%s questionnaires attached', $n[0], 'rooster-lms' ), $num( 0 ) );
				/* translators: %s: number of questionnaires. */
				$created = sprintf( _n( '%s starter questionnaire created', '%s starter questionnaires created', $n[1], 'rooster-lms' ), $num( 1 ) );
				/* translators: %s: number of levels. */
				$skipped = sprintf( _n( '%s level already asked', '%s levels already asked', $n[2], 'rooster-lms' ), $num( 2 ) );
				/* translators: 1: questionnaires attached, 2: starters created, 3: levels skipped (each with its number). */
				return sprintf( __( 'Satisfaction surveys set up: %1$s, %2$s, %3$s.', 'rooster-lms' ), $attached, $created, $skipped );
			case 'catalogue_category_added':
				/* translators: %s: number of courses. */
				return sprintf( _n( '%s course of the category was added to the catalogue.', '%s courses of the category were added to the catalogue.', $n[0], 'rooster-lms' ), $num( 0 ) );
			case 'privacy_cleaned':
				/* translators: %s: number of deleted accounts. */
				$users = sprintf( _n( '%s deleted account', '%s deleted accounts', $n[0], 'rooster-lms' ), $num( 0 ) );
				/* translators: %s: number of rows. */
				$rows = sprintf( _n( '%s row', '%s rows', $n[1], 'rooster-lms' ), $num( 1 ) );
				/* translators: 1: deleted accounts, 2: rows (each with its number). */
				return sprintf( __( 'Clean-up done: the data of %1$s removed (%2$s).', 'rooster-lms' ), $users, $rows );
			case 'privacy_clean_continues':
				/* translators: %s: number of deleted accounts. */
				$users = sprintf( _n( '%s deleted account', '%s deleted accounts', $n[0], 'rooster-lms' ), $num( 0 ) );
				/* translators: %s: number of rows. */
				$rows = sprintf( _n( '%s row', '%s rows', $n[1], 'rooster-lms' ), $num( 1 ) );
				/* translators: 1: deleted accounts, 2: rows (each with its number). */
				return sprintf( __( 'Clean-up started: the data of %1$s removed so far (%2$s). The rest continues in the background.', 'rooster-lms' ), $users, $rows );
			case 'cycle_started':
				/* translators: %s: cycle number. */
				return sprintf( __( 'A new cycle (%s) has started for the learner. Their earlier progress, attempts and certificates are kept as history.', 'rooster-lms' ), $num( 0 ) );
			case 'quiz_versions_created':
				/* translators: %s: number of questions. */
				$versions = sprintf( _n( '%s question got a new version; its past attempts were re-aligned to it (the Regrade screen shows how).', '%s questions got a new version; their past attempts were re-aligned to them (the Regrade screen shows how).', $n[0], 'rooster-lms' ), $num( 0 ) );
				if ( $n[1] <= 0 ) {
					return $versions;
				}
				/* translators: %s: number of questions. */
				$reworded = sprintf( _n( 'The wording of %s question was updated in place.', 'The wording of %s questions was updated in place.', $n[1], 'rooster-lms' ), $num( 1 ) );
				/* translators: 1: the sentence about new versions, 2: the sentence about wording updates. */
				return sprintf( __( '%1$s %2$s', 'rooster-lms' ), $versions, $reworded );
			case 'notifications_sent':
				/* translators: %s: number of e-mails. */
				$sent = sprintf( _n( '%s e-mail sent', '%s e-mails sent', $n[0], 'rooster-lms' ), $num( 0 ) );
				/* translators: %s: number of e-mails. */
				$skipped = sprintf( _n( '%s e-mail skipped', '%s e-mails skipped', $n[1], 'rooster-lms' ), $num( 1 ) );
				/* translators: %s: number of e-mails. */
				$failed = sprintf( _n( '%s e-mail failed', '%s e-mails failed', $n[2], 'rooster-lms' ), $num( 2 ) );
				/* translators: 1: e-mails sent, 2: e-mails skipped, 3: e-mails failed (each with its number). */
				return sprintf( __( 'Due notifications processed: %1$s, %2$s, %3$s.', 'rooster-lms' ), $sent, $skipped, $failed );
			case 'policy_saved':
			case 'policy_cleared':
			case 'cohort_saved':
				$saved = 'policy_cleared' === $key ? __( 'The changes were removed: the rules are inherited again.', 'rooster-lms' ) : ( 'cohort_saved' === $key ? __( 'Cohort saved.', 'rooster-lms' ) : __( 'Exam rules saved. They apply to attempts started from now on.', 'rooster-lms' ) );
				if ( $n[0] <= 0 ) {
					return $saved;
				}
				/* translators: %s: number of attempts. */
				return $saved . ' ' . sprintf( _n( 'The release of %s attempt whose results are not published yet moved to the new end of the class period.', 'The release of %s attempts whose results are not published yet moved to the new end of the class period.', $n[0], 'rooster-lms' ), $num( 0 ) );
			case 'cohort_members_saved':
				/* translators: %s: number of learners. */
				return sprintf( _n( 'Cohort learners saved: %s learner changed.', 'Cohort learners saved: %s learners changed.', $n[0], 'rooster-lms' ), $num( 0 ) );
			case 'release_done':
				/* translators: %s: number of attempts. */
				return sprintf( _n( 'Results released: %s attempt. Its learner sees the result now.', 'Results released: %s attempts. Their learners see the results now.', $n[0], 'rooster-lms' ), $num( 0 ) );
			case 'unit_archived':
				/* translators: %s: number of members moved to the nearest level above that takes members. */
				return sprintf( _n( 'Unit archived. %s member moved.', 'Unit archived. %s members moved.', $n[0], 'rooster-lms' ), $num( 0 ) );
			case 'offering_has_learners':
				if ( $n[0] <= 0 ) {
					return __( 'Learners are still active in this offering: close it, or withdraw them first.', 'rooster-lms' );
				}
				/* translators: %s: number of learners. */
				return sprintf( _n( '%s learner is still active in this offering: close it, or withdraw them first.', '%s learners are still active in this offering: close it, or withdraw them first.', $n[0], 'rooster-lms' ), $num( 0 ) );
			case 'offering_learners_added':
				/* translators: 1: number of learners added, 2: number of learners refused. */
				return sprintf( _n( '%1$s learner added to the offering (%2$s refused: not a member, or not enrolled in the course).', '%1$s learners added to the offering (%2$s refused: not members, or not enrolled in the course).', $n[0], 'rooster-lms' ), $num( 0 ), $num( 1 ) );
			case 'offering_learners_withdrawn':
				/* translators: %s: number of learners. */
				return sprintf( _n( '%s learner withdrawn from the offering. Their progress stays.', '%s learners withdrawn from the offering. Their progress stays.', $n[0], 'rooster-lms' ), $num( 0 ) );
			case 'cohort_members_joined':
				/* translators: %s: number of learners. */
				return sprintf( _n( '%s learner joined the cohort.', '%s learners joined the cohort.', $n[0], 'rooster-lms' ), $num( 0 ) );
			case 'cohort_members_left':
				/* translators: %s: number of learners. */
				return sprintf( _n( '%s learner left the cohort.', '%s learners left the cohort.', $n[0], 'rooster-lms' ), $num( 0 ) );
			case 'invitations_stopped':
				/* translators: %s: number of invitations. */
				$stopped = sprintf( _n( '%s invitation stopped.', '%s invitations stopped.', $n[0], 'rooster-lms' ), $num( 0 ) );
				if ( $n[1] <= 0 ) {
					return $stopped;
				}
				/* translators: %s: number of invitations. */
				return $stopped . ' ' . sprintf( _n( '%s was left as it was (already stopped, or not an RSVP invitation).', '%s were left as they were (already stopped, or not RSVP invitations).', $n[1], 'rooster-lms' ), $num( 1 ) );
			case 'bulk_archived':
			case 'bulk_restored':
			case 'bulk_deleted':
			case 'bulk_trashed':
				return self::bulk_message( $key, $n );
			case 'org_delete_started':
				return self::org_delete_started( $n );
			case 'org_delete_too_many':
				/* translators: %s: the most organisations one permanent delete takes. */
				return sprintf( __( 'Select at most %s organisations to delete permanently at a time. Nothing was changed.', 'rooster-lms' ), number_format_i18n( \RoosterLMS\Orgs\OrgDeletion::MAX ) );
			case 'multi_unit_in_use':
				/* translators: %s: number of members. */
				return sprintf( _n( 'Nothing was saved: %s member still belongs to several units. End their other units first.', 'Nothing was saved: %s members still belong to several units. End their other units first.', $n[0], 'rooster-lms' ), $num( 0 ) );
			case 'multi_org_in_use':
				/* translators: %s: number of members. */
				return sprintf( _n( 'Nothing was saved: %s member also belongs to another organisation.', 'Nothing was saved: %s members also belong to another organisation.', $n[0], 'rooster-lms' ), $num( 0 ) );
			case 'role_assignments_revoked':
				/* translators: %s: number of role assignments. */
				return sprintf( _n( '%s role assignment revoked.', '%s role assignments revoked.', $n[0], 'rooster-lms' ), $num( 0 ) );
			case 'w2_bulk_updated':
				/* translators: %s: number of items. */
				$done = sprintf( _n( '%s item changed.', '%s items changed.', $n[0], 'rooster-lms' ), $num( 0 ) );
				/* translators: %s: number of items. */
				return $n[2] > 0 ? $done . ' ' . sprintf( _n( '%s item could not be changed.', '%s items could not be changed.', $n[2], 'rooster-lms' ), $num( 2 ) ) : $done;
			case 'seat_pools_cleared':
				/* translators: %s: number of seat pools. */
				return sprintf( _n( '%s seat pool cleared.', '%s seat pools cleared.', $n[0], 'rooster-lms' ), $num( 0 ) );
			case 'cs_learners_added':
				/* translators: %s: number of learners. */
				$out = sprintf( _n( '%s learner added to the course.', '%s learners added to the course.', $n[0], 'rooster-lms' ), $num( 0 ) );
				/* translators: %s: number of people. */
				$out .= $n[1] > 0 ? ' ' . sprintf( _n( '%s was a learner already.', '%s were learners already.', $n[1], 'rooster-lms' ), $num( 1 ) ) : '';
				/* translators: %s: number of people. */
				return $out . ( $n[2] > 0 ? ' ' . sprintf( _n( '%s person could not be added.', '%s people could not be added.', $n[2], 'rooster-lms' ), $num( 2 ) ) : '' );
			case 'cs_course_marked':
			case 'cs_course_marked_completed':
				/* translators: %s: number of lessons. */
				$out  = sprintf( _n( '%s lesson marked as completed.', '%s lessons marked as completed.', $n[0], 'rooster-lms' ), $num( 0 ) );
				$out .= 'cs_course_marked_completed' === $key ? ' ' . __( 'The course is completed.', 'rooster-lms' ) : '';
				/* translators: %s: number of lessons. */
				return $out . ( $n[2] > 0 ? ' ' . sprintf( _n( '%s lesson could not be marked.', '%s lessons could not be marked.', $n[2], 'rooster-lms' ), $num( 2 ) ) : '' );
			case 'cs_learners_removed':
				/* translators: %s: number of learners. */
				$out = sprintf( _n( '%s learner removed from the course. Their progress and certificates are kept.', '%s learners removed from the course. Their progress and certificates are kept.', $n[0], 'rooster-lms' ), $num( 0 ) );
				/* translators: %s: number of learners. */
				return $out . ( $n[2] > 0 ? ' ' . sprintf( _n( '%s learner could not be removed.', '%s learners could not be removed.', $n[2], 'rooster-lms' ), $num( 2 ) ) : '' );
			case 'cl_requests_approved':
			case 'cl_requests_rejected':
				$out = 'cl_requests_approved' === $key
					/* translators: %s: number of requests. */
					? sprintf( _n( '%s request approved: the learner is enrolled and told by e-mail.', '%s requests approved: the learners are enrolled and told by e-mail.', $n[0], 'rooster-lms' ), $num( 0 ) )
					/* translators: %s: number of requests. */
					: sprintf( _n( '%s request rejected: the learner is told by e-mail.', '%s requests rejected: the learners are told by e-mail.', $n[0], 'rooster-lms' ), $num( 0 ) );
				if ( $n[1] > 0 ) {
					/* translators: %s: number of requests. */
					$out .= ' ' . sprintf( _n( '%s was no longer waiting, or is not yours to decide.', '%s were no longer waiting, or are not yours to decide.', $n[1], 'rooster-lms' ), $num( 1 ) );
				}
				if ( $n[2] > 0 ) {
					/* translators: %s: number of requests. */
					$out .= ' ' . sprintf( _n( '%s could not be enrolled and is still waiting.', '%s could not be enrolled and are still waiting.', $n[2], 'rooster-lms' ), $num( 2 ) );
				}
				return $out;
			case 'cs_import_started':
				/* translators: %s: number of learners. */
				$out = sprintf( _n( 'The enrolment of %s learner of the list has started; its progress shows below.', 'The enrolment of %s learners of the list has started; its progress shows below.', $n[0], 'rooster-lms' ), $num( 0 ) );
				/* translators: %s: number of rows. */
				return $out . ( $n[1] > 0 ? ' ' . sprintf( _n( '%s row named no account of this site.', '%s rows named no account of this site.', $n[1], 'rooster-lms' ), $num( 1 ) ) : '' );
			case 'qx_import_done':
				/* translators: %s: number of questions. */
				$changed = sprintf( _n( '%s question changed', '%s questions changed', $n[0], 'rooster-lms' ), $num( 0 ) );
				/* translators: %s: number of questions. */
				$added = sprintf( _n( '%s question added', '%s questions added', $n[1], 'rooster-lms' ), $num( 1 ) );
				/* translators: %s: number of quizzes or banks. */
				$where = sprintf( _n( 'in %s quiz or bank', 'in %s quizzes or banks', $n[2], 'rooster-lms' ), $num( 2 ) );
				/* translators: 1: questions changed, 2: questions added, 3: in how many quizzes. */
				$out = sprintf( __( 'Imported: %1$s and %2$s %3$s.', 'rooster-lms' ), $changed, $added, $where );
				return $out . ' ' . __( 'The import card shows how the past attempts were re-aligned.', 'rooster-lms' );
			case 'qx_import_undone':
				/* translators: %s: number of questions. */
				$back = sprintf( _n( '%s question is back as it was', '%s questions are back as they were', $n[0], 'rooster-lms' ), $num( 0 ) );
				/* translators: %s: number of questions. */
				$removed = sprintf( _n( '%s new one removed', '%s new ones removed', $n[1], 'rooster-lms' ), $num( 1 ) );
				/* translators: 1: questions restored, 2: questions removed. */
				$out = sprintf( __( 'The last import was undone: %1$s, %2$s.', 'rooster-lms' ), $back, $removed );
				/* translators: %s: number of questions. */
				return $out . ( $n[2] > 0 ? ' ' . sprintf( _n( '%s question changed since the import was left as it is.', '%s questions changed since the import were left as they are.', $n[2], 'rooster-lms' ), $num( 2 ) ) : '' );
			case 'cs_import_nobody':
				/* translators: %s: number of rows. */
				return sprintf( _n( 'Nothing was imported: the %s row of the list names no account of this site.', 'Nothing was imported: none of the %s rows of the list names an account of this site.', $n[1], 'rooster-lms' ), $num( 1 ) );
			default:
				return '';
		}
	}

	private static function org_delete_started( array $n ): string {
		$org = 1 === $n[0] && $n[1] > 0 && current_user_can( AdminModule::ORGS_CAP ) ? Services::org_repo()->get( $n[1] ) : null; // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster site capability (Core\Capabilities::SITE).
		if ( null !== $org ) {
			/* translators: %s: organisation name, already in quotes. */
			return sprintf( __( 'Deletion of %s has started; it disappears from the list when it is done.', 'rooster-lms' ), Uses::quote( $org->name ) );
		}
		/* translators: %s: number of organisations. */
		return sprintf( _n( 'Deletion of %s organisation has started; it disappears from the list when it is done.', 'Deletion of %s organisations has started; they disappear from the list when it is done.', $n[0], 'rooster-lms' ), number_format_i18n( $n[0] ) );
	}

	private static function bulk_message( string $key, array $n ): string {
		$num = static fn( int $i ): string => number_format_i18n( $n[ $i ] );
		switch ( $key ) {
			case 'bulk_archived':
				/* translators: %s: number of items. */
				$parts = array( sprintf( _n( '%s item archived.', '%s items archived.', $n[0], 'rooster-lms' ), $num( 0 ) ) );
				/* translators: %s: number of items. */
				$failed = sprintf( _n( '%s item could not be archived.', '%s items could not be archived.', $n[2], 'rooster-lms' ), $num( 2 ) );
				break;
			case 'bulk_restored':
				/* translators: %s: number of items. */
				$parts = array( sprintf( _n( '%s item restored.', '%s items restored.', $n[0], 'rooster-lms' ), $num( 0 ) ) );
				/* translators: %s: number of items. */
				$failed = sprintf( _n( '%s item could not be restored.', '%s items could not be restored.', $n[2], 'rooster-lms' ), $num( 2 ) );
				break;
			case 'bulk_trashed':
				/* translators: %s: number of items. */
				$parts = array( sprintf( _n( '%s item moved to the Trash.', '%s items moved to the Trash.', $n[0], 'rooster-lms' ), $num( 0 ) ) );
				/* translators: %s: number of items. */
				$failed = sprintf( _n( '%s item could not be moved to the Trash.', '%s items could not be moved to the Trash.', $n[2], 'rooster-lms' ), $num( 2 ) );
				break;
			default:
				/* translators: %s: number of items. */
				$parts = array( sprintf( _n( '%s item deleted.', '%s items deleted.', $n[0], 'rooster-lms' ), $num( 0 ) ) );
				/* translators: %s: number of items. */
				$failed = sprintf( _n( '%s item could not be deleted.', '%s items could not be deleted.', $n[2], 'rooster-lms' ), $num( 2 ) );
		}
		if ( $n[1] > 0 ) {
			/* translators: %s: number of items. */
			$parts[] = sprintf( _n( '%s item is still in use and was not deleted.', '%s items are still in use and were not deleted.', $n[1], 'rooster-lms' ), $num( 1 ) );
		}
		if ( $n[2] > 0 ) {
			$parts[] = $failed;
		}
		return implode( ' ', $parts );
	}

	public static function set_detail( string $key, array $detail ): void {
		$user = get_current_user_id();
		if ( $user <= 0 || ! self::exists( $key ) ) {
			return;
		}
		$items = array();
		foreach ( array_slice( (array) ( $detail['items'] ?? array() ), 0, self::DETAIL_ITEMS ) as $item ) {
			if ( is_array( $item ) && ( '' !== (string) ( $item['name'] ?? '' ) || '' !== (string) ( $item['sentence'] ?? '' ) ) ) {
				$items[] = array(
					'name'     => (string) ( $item['name'] ?? '' ),
					'sentence' => (string) ( $item['sentence'] ?? '' ),
				);
			}
		}
		$type = (string) ( $detail['type'] ?? '' );
		set_transient(
			self::detail_key( $user ),
			array(
				'key'          => $key,
				'type'         => in_array( $type, array( 'success', 'info', 'warning', 'error' ), true ) ? $type : (string) ( self::get( $key )['type'] ?? 'info' ),
				'message'      => (string) ( $detail['message'] ?? '' ),
				'items'        => $items,
				'action_url'   => (string) ( $detail['action_url'] ?? '' ),
				'action_label' => (string) ( $detail['action_label'] ?? '' ),
			),
			self::DETAIL_TTL
		);
	}

	public static function take_detail( string $key ): ?array {
		$user = get_current_user_id();
		if ( $user <= 0 || '' === $key ) {
			return null;
		}
		$held = get_transient( self::detail_key( $user ) );
		if ( ! is_array( $held ) || ( $held['key'] ?? '' ) !== $key ) {
			return null;
		}
		delete_transient( self::detail_key( $user ) );
		return array(
			'key'          => $key,
			'type'         => (string) ( $held['type'] ?? 'info' ),
			'message'      => (string) ( $held['message'] ?? '' ),
			'items'        => array_values( array_filter( (array) ( $held['items'] ?? array() ), 'is_array' ) ),
			'action_url'   => (string) ( $held['action_url'] ?? '' ),
			'action_label' => (string) ( $held['action_label'] ?? '' ),
		);
	}

	public static function detail_html( string $key ): string {
		$detail = self::take_detail( $key );
		if ( null === $detail ) {
			return '';
		}
		if ( \RoosterLMS\UI\Ui::kit_markup() ) {
			$parts = self::detail_parts( $detail, true );
			return $parts[0] . ( '' !== $parts[1] ? '<p>' . $parts[1] . '</p>' : '' );
		}
		$parts = self::detail_parts( $detail, false );
		$html  = $parts[0] . $parts[1];
		return '' === $html ? '' : '<div class="rooster-lms-notice__detail">' . $html . '</div>';
	}

	private static function detail_parts( array $detail, bool $kit ): array {
		$html = '' !== $detail['message'] ? '<p>' . esc_html( $detail['message'] ) . '</p>' : '';
		if ( array() !== $detail['items'] ) {
			$html .= $kit ? '<ul>' : '<ul class="rooster-lms-notice__items">';
			foreach ( array_slice( $detail['items'], 0, self::DETAIL_ITEMS_SHOWN ) as $item ) {
				$name     = (string) ( $item['name'] ?? '' );
				$sentence = (string) ( $item['sentence'] ?? '' );
				if ( '' === $name ) {
					$line = $sentence;
				} elseif ( '' === $sentence ) {
					$line = Uses::quote( $name );
				} else {
					/* translators: 1: the name of an item, already in quotes; 2: what happened to it or why it was refused. */
					$line = sprintf( __( '%1$s: %2$s', 'rooster-lms' ), Uses::quote( $name ), $sentence );
				}
				$html .= '<li>' . esc_html( $line ) . '</li>';
			}
			$more = count( $detail['items'] ) - self::DETAIL_ITEMS_SHOWN;
			if ( $more > 0 ) {
				/* translators: %s: number of further items. */
				$html .= '<li>' . esc_html( sprintf( _n( 'and %s other', 'and %s others', $more, 'rooster-lms' ), number_format_i18n( $more ) ) ) . '</li>';
			}
			$html .= '</ul>';
		}
		$action = '';
		if ( '' !== $detail['action_url'] && '' !== $detail['action_label'] ) {
			$action = $kit
				? \RoosterLMS\UI\Ui::button(
					(string) $detail['action_label'],
					'secondary',
					array(
						'href' => (string) $detail['action_url'],
						'size' => 'sm',
					)
				)
				: '<p><a class="button button-small" href="' . esc_url( $detail['action_url'] ) . '">' . esc_html( $detail['action_label'] ) . '</a></p>';
		}
		return array( $html, $action );
	}

	private static function tone( string $type ): string {
		return 'error' === $type ? 'destructive' : ( in_array( $type, array( 'success', 'info', 'warning' ), true ) ? $type : 'info' );
	}

	private static function detail_key( int $user_id ): string {
		return self::DETAIL . '_' . $user_id;
	}

	public static function provider_notice( DomainError $e, string $default_key ): string {
		$user = get_current_user_id();
		if ( $user <= 0 || ! ProviderErrors::is_provider( $e ) ) {
			return $default_key;
		}
		$default = self::get( $default_key )['message'] ?? $e->error->message();
		$message = ProviderErrors::message( $e, $default );
		$url     = ProviderErrors::help_url( $e );
		if ( $message === $default && '' === $url ) {
			return $default_key;
		}
		set_transient(
			self::provider_key( $user ),
			array(
				'message' => $message,
				'url'     => $url,
			),
			self::PROVIDER_TTL
		);
		return self::PROVIDER_MESSAGE;
	}

	private static function provider_key( int $user_id ): string {
		return 'rooster_lms_provider_msg_' . $user_id;
	}

	public static function url( string $url, string $key, array $counts = array() ): string {
		if ( ! self::exists( $key ) ) {
			return $url;
		}
		$args = array( self::ARG => $key );
		foreach ( array_slice( array_values( $counts ), 0, 3 ) as $i => $count ) {
			$args[ Request::COUNT_ARGS[ $i ] ] = max( 0, (int) $count );
		}
		return View::sign( add_query_arg( $args, $url ) );
	}

	public static function of_change( ChangeResult $result ): array {
		if ( $result->run_id > 0 ) {
			return array( 'change_queued', array( $result->learners ) );
		}
		if ( 0 === $result->learners && 0 === $result->grants_added && 0 === $result->grants_removed ) {
			return array( 'nothing_changed', array() );
		}
		return array( 'change_applied', array( $result->learners, $result->grants_added, $result->grants_removed ) );
	}

	public static function html( string $key, array $counts = array() ): string {
		$notice = self::get( $key, $counts );
		if ( null === $notice ) {
			return '';
		}
		$link = '' !== (string) ( $notice['url'] ?? '' ) ? ' <a href="' . esc_url( (string) $notice['url'] ) . '">' . esc_html__( 'How to fix this', 'rooster-lms' ) . '</a>' : '';
		if ( \RoosterLMS\UI\Ui::kit_markup() ) {
			$detail = self::take_detail( $key );
			$parts  = null === $detail ? array( '', '' ) : self::detail_parts( $detail, true );
			return \Rooster\Admin\Ui::notice(
				esc_html( $notice['message'] ) . $link,
				self::tone( (string) $notice['type'] ),
				array(
					'dismissible' => true,
					'detail'      => $parts[0],
					'actions'     => $parts[1],
					'attrs'       => array( 'data-rooster-lms-notice' => $key ),
				)
			);
		}
		return sprintf(
			'<div class="notice notice-%1$s is-dismissible rooster-lms-notice" data-rooster-lms-notice="%2$s"><p>%3$s%4$s</p>%5$s</div>',
			esc_attr( $notice['type'] ),
			esc_attr( $key ),
			esc_html( $notice['message'] ),
			$link,
			self::detail_html( $key )
		);
	}

	public static function message_html( string $type, string $message ): string {
		$type = in_array( $type, array( 'success', 'info', 'warning', 'error' ), true ) ? $type : 'info';
		if ( \RoosterLMS\UI\Ui::kit_markup() ) {
			return \Rooster\Admin\Ui::notice( esc_html( $message ), self::tone( $type ), array( 'inline' => true ) );
		}
		return sprintf( '<div class="notice notice-%1$s inline rooster-lms-notice"><p>%2$s</p></div>', esc_attr( $type ), esc_html( $message ) );
	}

	public function render(): void {
		$key = Request::notice();
		if ( '' === $key || ! self::is_our_screen() ) {
			return;
		}
		\RoosterLMS\UI\Kses::out( self::html( $key, Request::notice_counts() ), \RoosterLMS\UI\Kses::admin() );
	}

	public static function is_our_screen(): bool {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( null === $screen ) {
			return false;
		}
		if ( in_array( $screen->post_type, array( PostTypes::COURSE, PostTypes::LESSON, PostTypes::QUIZ ), true ) && 'post' === $screen->base ) {
			return true;
		}
		if ( in_array( $screen->base, array( 'edit-tags', 'term' ), true ) && null !== CategoryTaxonomy::from_taxonomy( (string) $screen->taxonomy ) ) {
			return true;
		}
		foreach ( array_merge( AdminModule::PAGES, array( Home\HomePage::SLUG ) ) as $slug ) {
			if ( str_ends_with( (string) $screen->id, '_page_' . $slug ) ) {
				return true;
			}
		}
		return false;
	}
}

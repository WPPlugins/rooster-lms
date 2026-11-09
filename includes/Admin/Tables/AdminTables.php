<?php

namespace RoosterLMS\Admin\Tables;

defined( 'ABSPATH' ) || exit;

final class AdminTables {

	public const ALL = array(
		OrgsTable::ID                                     => OrgsTable::class,
		OrgMembersTable::ID                               => OrgMembersTable::class,
		OrgProgressTable::ID                              => OrgProgressTable::class,
		NotificationsTable::ID                            => NotificationsTable::class,
		ImportRunsTable::ID                               => ImportRunsTable::class,
		FindingsTable::ID                                 => FindingsTable::class,
		GradingTable::ID                                  => GradingTable::class,
		CertificatesTable::ID                             => CertificatesTable::class,
		CertTemplatesTable::ID                            => CertTemplatesTable::class,
		RegradeRowsTable::ID                              => RegradeRowsTable::class,
		RegradeKeptTable::ID                              => RegradeKeptTable::class,
		ReevalRowsTable::ID                               => ReevalRowsTable::class,
		QuizzesTable::ID                                  => QuizzesTable::class,
		LiveSessionsTable::ID                             => LiveSessionsTable::class,
		VenuesTable::ID                                   => VenuesTable::class,
		CohortMembersTable::ID                            => CohortMembersTable::class,
		CohortProgrammeMembersTable::ID                   => CohortProgrammeMembersTable::class,
		OrgAccommodationsTable::ID                        => OrgAccommodationsTable::class,
		OrgOfferingsTable::ID                             => OrgOfferingsTable::class,
		OfferingRosterTable::ID                           => OfferingRosterTable::class,
		OfferingCandidatesTable::ID                       => OfferingCandidatesTable::class,
		PlanAssignmentsTable::ID                          => PlanAssignmentsTable::class,
		RegradeHistoryTable::ID                           => RegradeHistoryTable::class,
		ReevalHistoryTable::ID                            => ReevalHistoryTable::class,
		'admin.units'                                     => UnitsTable::class,
		'admin.levels'                                    => LevelsTable::class,
		'admin.unit-roles'                                => UnitRolesTable::class,
		'admin.seat-pools'                                => SeatPoolsTable::class,
		'admin.offerings'                                 => OfferingsTable::class,
		'admin.cohorts'                                   => CohortsTable::class,
		InvitationsTable::ID                              => InvitationsTable::class,
		\RoosterLMS\Admin\MA\Tables\FaqTable::ID          => \RoosterLMS\Admin\MA\Tables\FaqTable::class,
		\RoosterLMS\Admin\MA\Tables\QaTable::ID           => \RoosterLMS\Admin\MA\Tables\QaTable::class,
		\RoosterLMS\Admin\MA\Tables\ReviewsTable::ID      => \RoosterLMS\Admin\MA\Tables\ReviewsTable::class,
		\RoosterLMS\Admin\MA\Tables\WaitlistsTable::ID    => \RoosterLMS\Admin\MA\Tables\WaitlistsTable::class,
		\RoosterLMS\Admin\MA\Tables\WaitlistEntriesTable::ID => \RoosterLMS\Admin\MA\Tables\WaitlistEntriesTable::class,
		\RoosterLMS\Admin\MA\Tables\PointsLedgerTable::ID => \RoosterLMS\Admin\MA\Tables\PointsLedgerTable::class,
		\RoosterLMS\Admin\MA\Tables\AssignmentQueueTable::ID => \RoosterLMS\Admin\MA\Tables\AssignmentQueueTable::class,
		\RoosterLMS\Admin\MA\Tables\GradebookTable::ID    => \RoosterLMS\Admin\MA\Tables\GradebookTable::class,
		AssignmentsTable::ID                              => AssignmentsTable::class,
		QuizReportsTable::ID                              => QuizReportsTable::class,
		CourseLearnersTable::ID                           => CourseLearnersTable::class,
		EnrolRequestsTable::ID                            => EnrolRequestsTable::class,
		\RoosterLMS\H5P\Admin\ContentsTable::ID           => \RoosterLMS\H5P\Admin\ContentsTable::class,
	);

	public static function register( $tables ): array {
		return array_merge( is_array( $tables ) ? $tables : array(), self::ALL );
	}
}

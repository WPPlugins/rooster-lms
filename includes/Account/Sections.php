<?php

namespace RoosterLMS\Account;

use RoosterLMS\Account\Render\Analytics;
use RoosterLMS\Account\Render\Announcements;
use RoosterLMS\Account\Render\Calendar;
use RoosterLMS\Account\Render\Embed;
use RoosterLMS\Account\Render\LearnerDashboard;
use RoosterLMS\Account\Render\Quizzes;
use RoosterLMS\Account\Render\SettingsSection;
use RoosterLMS\Account\Render\StaffDashboard;
use RoosterLMS\Account\Render\Students;
use RoosterLMS\Blocks\OrgContext;
use RoosterLMS\Core\Settings;
use RoosterLMS\Domain\Services;
use RoosterLMS\Orgs\AdminGuard;

defined( 'ABSPATH' ) || exit;

final class Sections {

	public const ALWAYS = array( 'dashboard' );

	public const HIDDEN_MAX = 64;

	private static ?array $all = null;

	public static function all(): array {
		if ( null !== self::$all ) {
			return self::$all;
		}
		$core = self::core();
		$filtered = apply_filters( 'rooster_lms_account_sections', $core );
		$out      = array();
		foreach ( is_array( $filtered ) ? $filtered : $core as $section ) {
			if ( $section instanceof Section && $section->is_valid() ) {
				$out[ $section->mode . ':' . $section->slug ] = $section;
			}
		}
		$out = array_values( $out );
		usort(
			$out,
			static fn( Section $a, Section $b ): int => array( array_search( $a->group, Section::GROUPS, true ), $a->order, $a->slug ) <=> array( array_search( $b->group, Section::GROUPS, true ), $b->order, $b->slug )
		);
		self::$all = $out;
		return self::$all;
	}

	public static function for_viewer( AccountViewer $viewer, AccountMode $mode ): array {
		$hidden = AccountMode::LEARNER === $mode ? self::hidden() : array();
		return array_values( array_filter( self::all(), static fn( Section $s ): bool => $s->in_mode( $mode ) && ! in_array( $s->slug, $hidden, true ) && $s->visible( $viewer ) ) );
	}

	public static function hidden(): array {
		return self::clean_hidden( Settings::get( 'learner_menu_hidden' ) );
	}

	public static function offered(): array {
		$out = array();
		foreach ( self::all() as $section ) {
			if ( $section->in_mode( AccountMode::LEARNER ) && ! in_array( $section->slug, self::ALWAYS, true ) ) {
				$out[ $section->slug ] = $section->label;
			}
		}
		return $out;
	}

	public static function clean_hidden( $raw ): array {
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $slug ) {
			$slug = is_string( $slug ) ? strtolower( trim( $slug ) ) : '';
			if ( 1 === preg_match( Section::SLUG, $slug ) && ! in_array( $slug, self::ALWAYS, true ) && ! in_array( $slug, $out, true ) ) {
				$out[] = $slug;
			}
		}
		return array_slice( $out, 0, self::HIDDEN_MAX );
	}

	public static function resolve( AccountViewer $viewer, AccountMode $mode, string $slug ): ?Section {
		$visible = self::for_viewer( $viewer, $mode );
		foreach ( array( $slug, 'dashboard' ) as $wanted ) {
			foreach ( $visible as $section ) {
				if ( $section->slug === $wanted && ! $section->is_link() ) {
					return $section;
				}
			}
		}
		foreach ( $visible as $section ) {
			if ( ! $section->is_link() ) {
				return $section;
			}
		}
		return null;
	}

	public static function reset(): void {
		self::$all = null;
	}

	public static function group_labels(): array {
		return array(
			'main'          => __( 'Main', 'rooster-lms' ),
			'communication' => __( 'Communication', 'rooster-lms' ),
			'progress'      => __( 'Progress', 'rooster-lms' ),
			'account'       => __( 'Account and settings', 'rooster-lms' ),
		);
	}

	private static function core(): array {
		$everyone = static fn(): bool => true;
		return array(
			new Section( 'dashboard', __( 'Dashboard', 'rooster-lms' ), 'main', 'learner', 10, $everyone, LearnerDashboard::render( ... ), null, 'home' ),
			new Section( 'courses', __( 'My courses', 'rooster-lms' ), 'main', 'learner', 20, $everyone, static fn( AccountViewer $v ): string => Embed::block( 'my-courses', array( 'perPage' => 12 ) + ( OrgChoice::shows( $v ) ? array( 'showOrgs' => true ) : array() ) ), null, 'book' ),
			new Section( 'calendar', __( 'My calendar', 'rooster-lms' ), 'main', 'learner', 25, static fn( AccountViewer $v ): bool => $v->enrolments > 0 || $v->member, Calendar::learner( ... ), null, 'calendar' ),
			new Section( 'announcements', __( 'Announcements', 'rooster-lms' ), 'communication', 'learner', 10, static fn( AccountViewer $v ): bool => $v->member || $v->enrolments > 0, Announcements::learner( ... ), Announcements::new_count( ... ), 'megaphone' ),
			new Section( 'certificates', __( 'My certificates', 'rooster-lms' ), 'progress', 'learner', 10, $everyone, static fn(): string => Embed::block( 'my-certificates' ), null, 'award' ),
			new Section( 'quizzes', __( 'My quizzes', 'rooster-lms' ), 'progress', 'learner', 20, static fn( AccountViewer $v ): bool => $v->has_attempts, Quizzes::render( ... ), null, 'quiz' ),
			new Section( 'dashboard', __( 'Dashboard', 'rooster-lms' ), 'main', 'staff', 10, $everyone, StaffDashboard::render( ... ), null, 'home' ),
			new Section( 'organisation', __( 'Organisation portal', 'rooster-lms' ), 'main', 'staff', 20, self::has_portal( ... ), static fn(): string => Embed::block( 'org-portal' ), null, 'organisation' ),
			new Section(
				'course-editor',
				__( 'Courses', 'rooster-lms' ),
				'main',
				'staff',
				30,
				static fn( AccountViewer $v ): bool => $v->can( 'edit_rooster_courses' ) && ! AdminGuard::is_guarded( $v->id() ),
				null,
				null,
				'pencil',
				admin_url( 'edit.php?post_type=' . \RoosterLMS\Content\PostTypes::COURSE )
			),
			new Section( 'calendar', __( 'Teaching calendar', 'rooster-lms' ), 'main', 'staff', 25, Calendar::teaches( ... ), Calendar::staff( ... ), null, 'calendar' ),
			new Section( 'announcements', __( 'Announcements', 'rooster-lms' ), 'communication', 'staff', 10, static fn( AccountViewer $v ): bool => $v->announces(), Announcements::staff( ... ), null, 'megaphone' ),
			new Section( 'students', __( 'Students', 'rooster-lms' ), 'progress', 'staff', 10, static fn( AccountViewer $v ): bool => $v->sees_learners(), Students::render( ... ), null, 'users' ),
			new Section( 'grading', __( 'Grading', 'rooster-lms' ), 'progress', 'staff', 20, static fn( AccountViewer $v ): bool => $v->grades(), static fn(): string => Embed::block( 'grading-queue' ), self::grading_badge( ... ), 'check' ),
			new Section( 'analytics', __( 'Analytics', 'rooster-lms' ), 'progress', 'staff', 30, static fn( AccountViewer $v ): bool => $v->sees_learners(), Analytics::render( ... ), null, 'chart' ),
			new Section( 'settings', __( 'Settings', 'rooster-lms' ), 'account', 'both', 10, $everyone, SettingsSection::render( ... ), null, 'gear' ),
		);
	}

	public static function has_portal( AccountViewer $viewer ): bool {
		if ( OrgContext::picks_org( $viewer->scope ) ) {
			return true;
		}
		if ( array() === $viewer->staff_org_ids() ) {
			return false;
		}
		$ctx = OrgContext::resolve();
		return null !== $ctx && array() !== $ctx->tabs();
	}

	public static function grading_badge( AccountViewer $viewer ): ?int {
		$count = Services::grading_queue()->pending_count( Services::grade_access()->scope_for( $viewer->id() ), $viewer->id() );
		return $count > 0 ? $count : null;
	}

	public static function grading_badge_cached( AccountViewer $viewer ): int {
		return (int) $viewer->badge( 'staff:grading', static fn(): ?int => self::grading_badge( $viewer ) );
	}
}

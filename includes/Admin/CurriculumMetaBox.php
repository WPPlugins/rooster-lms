<?php

namespace RoosterLMS\Admin;

defined( 'ABSPATH' ) || exit;

use RoosterLMS\Assessment\QuizCompletion;
use RoosterLMS\Assessment\QuizMode;
use RoosterLMS\Assessment\QuizVersions;
use RoosterLMS\Content\CompletionRule;
use RoosterLMS\Content\Course;
use RoosterLMS\Content\CourseSettings;
use RoosterLMS\Content\CourseVisibility;
use RoosterLMS\Content\CurriculumLayout;
use RoosterLMS\Content\EnrolPolicy;
use RoosterLMS\Content\ItemRules;
use RoosterLMS\Content\ObjectState;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\Placement;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Content\PrereqRule;
use RoosterLMS\Content\Prerequisite;
use RoosterLMS\Content\Section;
use RoosterLMS\Content\StaffRole;
use RoosterLMS\Content\UnitType;
use RoosterLMS\Content\UnlockRule;
use RoosterLMS\Core\Settings;
use RoosterLMS\Data\DbError;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Admin\Field;
use RoosterLMS\Domain\Users;
use RoosterLMS\I18n\Fold;
use RoosterLMS\I18n\Format;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\UI\Kses;

final class CurriculumMetaBox {

	public const ID = 'rooster-lms-course';

	public const AUDIENCES_ID   = 'rooster-lms-course-audiences';
	public const PREREQS_ID     = 'rooster-lms-course-prerequisites';
	public const ITEMS_ID       = 'rooster-lms-course-items';
	public const CERTIFICATE_ID = 'rooster-lms-certificate';

	public const NONCE_FIELD = 'rooster_lms_curriculum_nonce';

	public const FIELD = 'rooster_lms';

	private const VISIBILITIES = array( CourseVisibility::PUBLIC, CourseVisibility::ORG_ONLY, CourseVisibility::LINK_ONLY );

	public const LESSON_LIMIT = 200;

	private const POLICIES = array( EnrolPolicy::GRANTED, EnrolPolicy::OPEN );

	private const RULES = array( CompletionRule::ALL_REQUIRED, CompletionRule::PERCENT, CompletionRule::FINAL_QUIZ );

	public const COURSE_LIMIT = 500;

	public const TEMPLATE_LIMIT = 100;

	public const ACTIONS_HOOK = 'rooster_lms_curriculum_box_actions';

	public const REV_FIELD = 'rooster_lms_curriculum_rev';

	private const REASONS = array(
		'cycle'                => 'prerequisite_cycle',
		'self'                 => 'prerequisite_self',
		'not_found'            => 'prerequisite_not_found',
		'too_many'             => 'prerequisite_too_many',
		'unlock_days'          => 'unlock_days_invalid',
		'unlock_at'            => 'unlock_at_invalid',
		'certificate_template' => 'certificate_template_invalid',
	);

	private array $notices = array();

	private array $pending = array();

	public const PENDING_ARG = 'rooster_lms_aud';

	public const TOKEN_ARG = 'rooster_lms_aud_confirm';

	private array $done = array();

	private array $live_units = array();

	private int $live_course = 0;

	private int $screen_post = 0;

	public static function nonce_action( int $post_id ): string {
		return 'rooster_lms_curriculum_' . $post_id;
	}

	public function add(): void {
		add_meta_box( self::ID, __( 'Course settings and curriculum', 'rooster-lms' ), array( $this, 'render' ), PostTypes::COURSE, 'normal', 'high' );
	}

	public function notice( int $post_id ): string {
		return $this->notices[ $post_id ] ?? '';
	}

	public function redirect_location( $location, $post_id = 0 ): string {
		$location = is_string( $location ) ? $location : '';
		$key      = $this->notice( (int) $post_id );
		if ( '' === $key || '' === $location ) {
			return $location;
		}
		$pending = $this->pending[ (int) $post_id ] ?? null;
		if ( null === $pending ) {
			return Notices::url( $location, $key );
		}
		$location = add_query_arg(
			array(
				self::PENDING_ARG => implode( ',', $pending['ids'] ),
				self::TOKEN_ARG   => $pending['token'],
			),
			$location
		);
		return Notices::url( $location, $key, array( $pending['learners'], $pending['removed'] ) );
	}

	public function render( $post ): void {
		if ( ! $post instanceof \WP_Post ) {
			return;
		}
		$course_id = Services::course_repo()->id_for_post( (int) $post->ID );
		$course    = $course_id > 0 ? Services::course_repo()->get( $course_id ) : null;
		if ( null === $course ) {
			echo '<p>' . esc_html__( 'Save the course to edit its curriculum.', 'rooster-lms' ) . '</p>';
			return;
		}
		$editable = current_user_can( 'edit_post', $course->home_post_id );
		$this->render_notices( (int) $post->ID, $course, $editable );

		$outline = Services::curriculum_repo()->outline( $course->id );
		$items   = Services::curriculum_repo()->placements_of_course( $course->id );
		$homes   = array();
		$placed  = array();
		foreach ( $items as $placement ) {
			$homes[ $placement->item->unit_id ] = $placement->unit_home_post_id;
			$placed[]                           = $placement->item->unit_id;
		}
		$titles            = self::unit_titles( $placed, $homes );
		$quiz              = array();
		$modes             = array();
		$this->live_units  = array();
		$this->live_course = $course->id;
		$this->screen_post = (int) $post->ID;
		foreach ( Services::unit_repo()->get_many( $placed ) as $unit ) {
			$quiz[ $unit->id ] = UnitType::QUIZ === $unit->type;
			if ( UnitType::LIVE === $unit->type ) {
				$this->live_units[ $unit->id ] = true;
			}
			if ( $quiz[ $unit->id ] ) {
				$modes[ $unit->id ] = QuizMode::tryFrom( $unit->quiz_mode ) ?? QuizMode::GRADED;
			}
		}

		echo '<div class="rooster-lms-admin rooster-lms-course-box">';
		if ( $editable ) {
			wp_nonce_field( self::nonce_action( (int) $post->ID ), self::NONCE_FIELD, false );
		}
		$this->render_settings( $course, $editable );
		$this->render_audiences( $course, $editable );
		$this->render_prerequisites( $course, $editable );
		echo '<div class="rooster-lms-curriculum-part" id="' . esc_attr( self::ITEMS_ID ) . '" data-rooster-lms-curriculum-part="1">';
		if ( $editable ) {
			echo '<input type="hidden" name="' . esc_attr( self::REV_FIELD ) . '" value="' . esc_attr( Services::curriculum_repo()->rev( $course->id ) ) . '" />';
		}
		$this->render_sections( $outline->sections, $editable );
		$this->render_items( $items, $outline->sections, $titles, $editable, $quiz, $course->sequential, $modes );
		echo '</div>';
		PlacementPolicyBox::render( $course, $items, $quiz, $modes, $titles, $editable );
		if ( $editable ) {
			self::render_reevaluations( $modes, $titles );
			$this->render_add( $outline->sections, self::unit_choices( $placed ) );
			self::render_box_actions( $course->id );
			echo '<p class="description">' . esc_html__( 'Changes are saved when you save the course.', 'rooster-lms' ) . '</p>';
		}
		echo '</div>';
	}

	private static function render_box_actions( int $course_id ): void {
		echo '<div class="rooster-lms-box-actions">';
		do_action( 'rooster_lms_curriculum_box_actions', $course_id );
		echo '</div>';
	}

	public function save( $post_id ): void {
		$post_id = (int) $post_id;
		if ( $post_id <= 0 || isset( $this->done[ $post_id ] ) || ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE )
			|| wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) ) {
			return;
		}
		$in = $this->input( $post_id );
		if ( null === $in ) {
			return;
		}
		$this->done[ $post_id ] = true;
		$course_id              = Services::course_repo()->id_for_post( $post_id );
		$course                 = $course_id > 0 ? Services::course_repo()->get( $course_id ) : null;
		if ( null === $course ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $course->home_post_id ) ) {
			$this->notices[ $post_id ] = ErrorCode::FORBIDDEN->value;
			return;
		}
		foreach ( $in['add_lessons'] as $lesson_id ) {
			$lesson = get_post( $lesson_id );
			if ( ! $lesson instanceof \WP_Post || ! in_array( $lesson->post_type, array( PostTypes::LESSON, PostTypes::QUIZ ), true ) || ! current_user_can( 'edit_post', $lesson_id ) ) {
				$this->notices[ $post_id ] = ErrorCode::FORBIDDEN->value;
				return;
			}
		}
		$in['layout'] = '' === $in['rev'] || hash_equals( Services::curriculum_repo()->rev( $course->id ), $in['rev'] );
		try {
			Transaction::run(
				function () use ( $course, $in ): void {
					$this->apply( $course, $in );
				}
			);
		} catch ( DomainError $e ) {
			$this->notices[ $post_id ] = AdminPost::error_key( $e, self::REASONS );
			return;
		} catch ( DbError $e ) {
			$this->notices[ $post_id ] = ErrorCode::DB->value;
			return;
		}
		$this->save_audiences( $post_id, $course, $in );
		$policy = PlacementPolicyBox::save( $course );
		if ( '' !== $policy && '' === $this->notice( $post_id ) ) {
			$this->notices[ $post_id ] = $policy;
		}
		if ( ! $in['layout'] && '' === $this->notice( $post_id ) ) {
			$this->notices[ $post_id ] = 'curriculum_stale';
		}
	}

	private function save_audiences( int $post_id, Course $course, array $in ): void {
		if ( ! $in['audiences_present'] ) {
			return;
		}
		try {
			$result = Services::audiences()->set_course_audiences( $course->id, $in['audiences'], Actor::admin( get_current_user_id() ), $in['audiences_confirm'] );
		} catch ( DomainError $e ) {
			$this->notices[ $post_id ] = $e->error->value;
			return;
		} catch ( DbError $e ) {
			$this->notices[ $post_id ] = ErrorCode::DB->value;
			return;
		}
		if ( $result->needs_confirmation && ! $result->applied ) {
			$ids = $in['audiences'];
			sort( $ids );
			$this->notices[ $post_id ] = 'audiences_need_confirmation';
			$this->pending[ $post_id ] = array(
				'ids'      => $ids,
				'token'    => $result->confirm,
				'learners' => $result->learners,
				'removed'  => $result->grants_removed,
			);
		}
	}

	private function render_audiences( Course $course, bool $editable ): void {
		$current = Services::audience_repo()->for_courses( array( $course->id ) )[ $course->id ] ?? array();
		$audiences = array_values( array_filter( Services::audience_repo()->all(), static fn( $a ): bool => $a->is_active() || in_array( $a->id, $current, true ) ) );
		$labels    = Services::audience_repo()->names( array_map( static fn( $a ): int => $a->id, $audiences ), \RoosterLMS\I18n\Names::display_language() );
		foreach ( $audiences as $audience ) {
			if ( ! $audience->is_active() && isset( $labels[ $audience->id ] ) ) {
				/* translators: %s: name of an archived audience. */
				$labels[ $audience->id ] = sprintf( __( '%s (archived)', 'rooster-lms' ), $labels[ $audience->id ] );
			}
		}
		echo '<h3 id="' . esc_attr( self::AUDIENCES_ID ) . '">' . esc_html__( 'Audiences', 'rooster-lms' ) . '</h3>';
		if ( array() === $audiences ) {
			echo '<p class="description">' . esc_html__( 'No audiences exist yet. Audiences assign a course to the learners of chosen job roles in every organisation whose catalogue holds it.', 'rooster-lms' ) . '</p>';
			return;
		}
		if ( ! $editable ) {
			$names = array();
			foreach ( $audiences as $audience ) {
				if ( in_array( $audience->id, $current, true ) ) {
					$names[] = $labels[ $audience->id ] ?? $audience->name;
				}
			}
			echo '<p>' . esc_html( array() === $names ? __( 'None', 'rooster-lms' ) : implode( ', ', $names ) ) . '</p>';
			return;
		}
		$token  = 'audiences_need_confirmation' === Request::notice() ? Request::text( self::TOKEN_ARG, 128 ) : '';
		$chosen = '' !== $token ? Request::ints( self::PENDING_ARG ) : $current;
		$counts = Request::notice_counts();
		echo '<p class="description">' . esc_html__( 'In every organisation whose catalogue holds this course, the learners with a job role of a ticked audience get it.', 'rooster-lms' ) . '</p>';
		echo '<input type="hidden" name="' . esc_attr( self::FIELD ) . '[audiences_present]" value="1" />';
		echo '<fieldset><legend class="screen-reader-text">' . esc_html__( 'Audiences', 'rooster-lms' ) . '</legend><ul class="rooster-lms-checklist">';
		foreach ( $audiences as $audience ) {
			printf(
				'<li><label><input type="checkbox" name="%1$s[audiences][]" value="%2$d"%3$s /> %4$s</label></li>',
				esc_attr( self::FIELD ),
				(int) $audience->id,
				checked( in_array( $audience->id, $chosen, true ), true, false ),
				esc_html( $labels[ $audience->id ] ?? $audience->name )
			);
		}
		echo '</ul></fieldset>';
		if ( '' !== $token ) {
			printf(
				'<div class="notice notice-warning inline rooster-lms-box-notice"><p>%1$s %2$s</p><p><label><input type="checkbox" name="%3$s[audiences_confirm]" value="%4$s" /> %5$s</label></p></div>',
				esc_html(
					sprintf(
						/* translators: %s: number of course assignments. */
						_n( 'This change removes %s course assignment.', 'This change removes %s course assignments.', $counts[1], 'rooster-lms' ),
						number_format_i18n( $counts[1] )
					)
				),
				esc_html(
					sprintf(
						/* translators: %s: number of learners. */
						_n( 'It affects %s learner.', 'It affects %s learners.', $counts[0], 'rooster-lms' ),
						number_format_i18n( $counts[0] )
					)
				),
				esc_attr( self::FIELD ),
				esc_attr( $token ),
				esc_html__( 'Yes, save these audiences', 'rooster-lms' )
			);
		}
	}

	private function input( int $post_id ): ?array {
		if ( ! Request::posted_nonce_valid( self::NONCE_FIELD, self::nonce_action( $post_id ) ) ) {
			return null;
		}
		$raw = Request::posted_array( self::FIELD );

		$int  = static fn( $value ): int => is_scalar( $value ) ? absint( $value ) : 0;
		$text = static fn( $value, int $max ): string => is_scalar( $value ) ? mb_substr( trim( (string) $value ), 0, $max ) : '';
		$out  = array(
			'visibility'         => $int( $raw['visibility'] ?? 0 ),
			'enrol_policy'       => $int( $raw['enrol_policy'] ?? 0 ),
			'completion_rule'    => $int( $raw['completion_rule'] ?? 0 ),
			'completion_percent' => $int( $raw['completion_percent'] ?? 0 ),
			'sections'           => array(),
			'new_section'        => $text( $raw['new_section'] ?? '', 255 ),
			'items'              => array(),
			'add_lessons'        => array(),
			'add_to'             => sanitize_key( $text( $raw['add_to'] ?? '', 20 ) ),
			'audiences_present'  => ! empty( $raw['audiences_present'] ),
			'audiences'          => array(),
			'audiences_confirm'  => $text( $raw['audiences_confirm'] ?? '', 128 ),
			'sequential_present' => ! empty( $raw['sequential_present'] ),
			'sequential'         => ! empty( $raw['sequential'] ),
			'certificate'        => isset( $raw['certificate_tpl'] ) && is_scalar( $raw['certificate_tpl'] ) && is_numeric( $raw['certificate_tpl'] ) ? max( -1, (int) $raw['certificate_tpl'] ) : null,
			'points_present'     => ! empty( $raw['points_present'] ),
			'points'             => array(
				\RoosterLMS\Points\PointsEvent::CERTIFICATE_ISSUED->value     => self::points_input( $raw['certificate_points'] ?? '' ),
				\RoosterLMS\Points\PointsEvent::ATTENDANCE_CERTIFICATE->value => self::points_input( $raw['attendance_points'] ?? '' ),
			),
			'prereqs_present'    => ! empty( $raw['prereqs_present'] ),
			'prereqs'            => array(),
			'prereq_add'         => $int( $raw['prereq_add'] ?? 0 ),
			'prereq_add_rule'    => $int( $raw['prereq_add_rule'] ?? 0 ),
			'prereq_add_min'     => $int( $raw['prereq_add_min'] ?? 0 ),
			'rev'                => 1 === preg_match( '/^[0-9a-f]{40}$/', Request::posted_key( self::REV_FIELD ) ) ? Request::posted_key( self::REV_FIELD ) : '',
			'layout'             => true,
		);
		foreach ( is_array( $raw['prereqs'] ?? null ) ? $raw['prereqs'] : array() as $id => $prereq ) {
			if ( absint( $id ) > 0 && is_array( $prereq ) ) {
				$out['prereqs'][ absint( $id ) ] = array(
					'rule'   => $int( $prereq['rule'] ?? 0 ),
					'min'    => $int( $prereq['min'] ?? 0 ),
					'remove' => ! empty( $prereq['remove'] ),
				);
			}
		}
		foreach ( is_array( $raw['audiences'] ?? null ) ? $raw['audiences'] : array() as $audience ) {
			$audience = $int( $audience );
			if ( $audience > 0 && ! in_array( $audience, $out['audiences'], true ) ) {
				$out['audiences'][] = $audience;
			}
		}
		foreach ( is_array( $raw['sections'] ?? null ) ? $raw['sections'] : array() as $id => $section ) {
			if ( absint( $id ) > 0 && is_array( $section ) ) {
				$out['sections'][ absint( $id ) ] = array(
					'title'    => $text( $section['title'] ?? '', 255 ),
					'position' => $int( $section['position'] ?? 0 ),
					'remove'   => ! empty( $section['remove'] ),
				);
			}
		}
		foreach ( is_array( $raw['items'] ?? null ) ? $raw['items'] : array() as $id => $item ) {
			if ( absint( $id ) > 0 && is_array( $item ) ) {
				$out['items'][ absint( $id ) ] = array(
					'section'  => $int( $item['section'] ?? 0 ),
					'position' => $int( $item['position'] ?? 0 ),
					'required' => ! empty( $item['required'] ),
					'preview'  => ! empty( $item['preview'] ),
					'remove'   => ! empty( $item['remove'] ),
					'rules'    => isset( $item['unlock'] ) ? array(
						'unlock'          => $int( $item['unlock'] ),
						'days'            => isset( $item['unlock_days'] ) && is_scalar( $item['unlock_days'] ) && is_numeric( trim( (string) $item['unlock_days'] ) ) ? (int) $item['unlock_days'] : null,
						'at'              => $text( $item['unlock_at'] ?? '', 25 ),
						'quiz_completion' => $int( $item['quiz_completion'] ?? 0 ),
					) : null,
				);
			}
		}
		foreach ( is_array( $raw['add_lessons'] ?? null ) ? $raw['add_lessons'] : array() as $lesson ) {
			$lesson = $int( $lesson );
			if ( $lesson > 0 && ! in_array( $lesson, $out['add_lessons'], true ) ) {
				$out['add_lessons'][] = $lesson;
			}
		}
		return $out;
	}

	private function apply( Course $course, array $in ): void {
		$actor      = Actor::admin( get_current_user_id() );
		$courses    = Services::courses();
		$curriculum = Services::curriculum();

		$courses->update_settings( $course->id, $this->settings( $course, $in ), $actor );
		if ( ! empty( $in['points_present'] ) ) {
			\RoosterLMS\Points\CoursePoints::set( $course->id, $in['points'], $actor );
		}

		$sections = $this->sections( $course->id );
		$items    = $this->items( $course->id );
		if ( empty( $in['layout'] ) ) {
			$in['sections']    = array();
			$in['new_section'] = '';
			$in['add_to']      = 'new' === $in['add_to'] ? '0' : $in['add_to'];
			foreach ( $in['items'] as $id => $item ) {
				$in['items'][ $id ]['remove']   = false;
				$in['items'][ $id ]['section']  = null === ( $items[ $id ] ?? null ) ? 0 : (int) $items[ $id ]->item->section_id;
				$in['items'][ $id ]['position'] = 0;
			}
		}

		foreach ( $in['sections'] as $id => $section ) {
			if ( $section['remove'] && isset( $sections[ $id ] ) ) {
				$curriculum->remove_section( $id, $actor );
				unset( $sections[ $id ] );
			}
		}
		foreach ( $in['items'] as $id => $item ) {
			if ( $item['remove'] && isset( $items[ $id ] ) ) {
				$curriculum->remove_item( $id, $actor );
				unset( $items[ $id ] );
			}
		}

		$lang  = NameFields::posted_language();
		$shown = '' === $lang ? array() : self::section_titles( array_intersect_key( $sections, $in['sections'] ), $lang );
		foreach ( $in['sections'] as $id => $section ) {
			if ( ! isset( $sections[ $id ] ) ) {
				continue;
			}
			if ( '' !== $lang ) {
				$was = $shown[ $id ] ?? $sections[ $id ]->title;
				if ( $was !== $section['title'] ) {
					Services::strings()->save_translation( TextObject::SECTION, $id, $sections[ $id ]->title, $lang, $section['title'], $actor );
				}
			} elseif ( '' !== $section['title'] && $section['title'] !== $sections[ $id ]->title ) {
				$curriculum->rename_section( $id, $section['title'], $actor );
			}
		}

		$new_section = 0;
		if ( '' !== $in['new_section'] ) {
			$added       = $curriculum->add_section( $course->id, $in['new_section'], $actor );
			$new_section = $added->id;
			NameFields::created( TextObject::SECTION, $added->id, $added->title );
		}

		if ( array() !== $in['add_lessons'] ) {
			$target = 0;
			if ( 'new' === $in['add_to'] ) {
				$target = $new_section;
			} elseif ( isset( $sections[ absint( $in['add_to'] ) ] ) ) {
				$target = absint( $in['add_to'] );
			}
			$units = array();
			foreach ( $in['add_lessons'] as $lesson_id ) {
				$unit = $courses->ensure_unit_for_post( $lesson_id );
				if ( $unit > 0 ) {
					$units[] = $unit;
				}
			}
			if ( array() !== $units ) {
				$curriculum->add_units( $course->id, $units, $target > 0 ? $target : null, $actor );
			}
		}

		foreach ( $in['items'] as $id => $item ) {
			if ( ! isset( $items[ $id ] ) ) {
				continue;
			}
			$current = $items[ $id ]->item;
			if ( $current->is_required !== $item['required'] || $current->is_preview !== $item['preview'] ) {
				$curriculum->set_item_flags( $id, $item['required'], $item['preview'], $actor );
			}
		}

		$units = array();
		foreach ( $items as $placement ) {
			$units[] = $placement->item->unit_id;
		}
		$types = Services::unit_repo()->get_many( $units );
		foreach ( $in['items'] as $id => $item ) {
			if ( ! isset( $items[ $id ] ) || null === $item['rules'] ) {
				continue;
			}
			$current = $items[ $id ]->item;
			$is_quiz = isset( $types[ $current->unit_id ] ) && UnitType::QUIZ === $types[ $current->unit_id ]->type;
			$rules   = self::rules( $item['rules'], $current->rules, $is_quiz );
			if ( ! $rules->equals( $current->rules ) ) {
				$curriculum->set_item_rules( $id, $rules, $actor );
			}
		}

		$curriculum->apply_layout( $course->id, $this->layout( $course->id, $in ), $actor );

		if ( $in['prereqs_present'] ) {
			Services::prerequisites()->set( $course->id, $this->prerequisites( $course->id, $in ), $actor );
		}
	}

	private static function rules( array $in, ItemRules $current, bool $is_quiz ): ItemRules {
		$unlock     = UnlockRule::tryFrom( $in['unlock'] ) ?? $current->unlock;
		$completion = $is_quiz ? ( QuizCompletion::tryFrom( $in['quiz_completion'] ) ?? $current->quiz_completion ) : $current->quiz_completion;
		$days       = UnlockRule::DAYS_AFTER_ENROLMENT === $unlock ? $in['days'] : null;
		$at         = null;
		if ( UnlockRule::ON_DATE === $unlock ) {
			$at = null !== $current->at && self::utc_to_local( $current->at ) === $in['at'] ? $current->at : self::local_to_utc( $in['at'] );
		}
		return new ItemRules( $unlock, $days, $at, $completion );
	}

	private function prerequisites( int $course_id, array $in ): array {
		$out = array();
		foreach ( Services::prerequisite_repo()->for_courses( array( $course_id ) )[ $course_id ] ?? array() as $p ) {
			$posted = $in['prereqs'][ $p->requires_course_id ] ?? null;
			if ( null === $posted ) {
				$out[ $p->requires_course_id ] = $p;
				continue;
			}
			if ( $posted['remove'] ) {
				continue;
			}
			$rule                          = PrereqRule::tryFrom( $posted['rule'] ) ?? $p->rule;
			$min                           = PrereqRule::PERCENT === $rule ? max( 1, min( 100, $posted['min'] > 0 ? $posted['min'] : $p->min_percent ) ) : 100;
			$out[ $p->requires_course_id ] = new Prerequisite( $course_id, $p->requires_course_id, $rule, $min );
		}
		if ( $in['prereq_add'] > 0 && ! isset( $out[ $in['prereq_add'] ] ) ) {
			$rule                     = PrereqRule::tryFrom( $in['prereq_add_rule'] ) ?? PrereqRule::COMPLETED;
			$min                      = PrereqRule::PERCENT === $rule ? max( 1, min( 100, $in['prereq_add_min'] > 0 ? $in['prereq_add_min'] : 100 ) ) : 100;
			$out[ $in['prereq_add'] ] = new Prerequisite( $course_id, $in['prereq_add'], $rule, $min );
		}
		return array_values( $out );
	}

	private function apply_staff( int $course_id, array $in, Actor $actor ): void {
		$staff   = Services::course_staff();
		$current = $staff->for_course( $course_id );
		foreach ( $in['staff'] as $user_id => $posted ) {
			if ( ! isset( $current[ $user_id ] ) ) {
				continue;
			}
			if ( $posted['remove'] ) {
				$staff->set( $course_id, $user_id, null, $actor );
				continue;
			}
			$role = StaffRole::from_slug( $posted['role'] );
			if ( null !== $role && $role !== $current[ $user_id ] ) {
				$staff->set( $course_id, $user_id, $role, $actor );
			}
		}
		$role = StaffRole::from_slug( $in['staff_add_role'] );
		if ( $in['staff_add_user'] > 0 && null !== $role ) {
			$staff->set( $course_id, $in['staff_add_user'], $role, $actor );
		}
	}

	private static function find_user( string $login ): int {
		$user = is_email( $login ) ? get_user_by( 'email', $login ) : false;
		$user = $user instanceof \WP_User ? $user : get_user_by( 'login', $login );
		return $user instanceof \WP_User ? (int) $user->ID : 0;
	}

	public static function local_to_utc( string $local ): ?string {
		$local = trim( $local );
		if ( 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})(?::(\d{2}))?$/', $local, $m )
			|| ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) || (int) $m[4] > 23 || (int) $m[5] > 59 || (int) ( $m[6] ?? 0 ) > 59 ) {
			return null;
		}
		$seconds = isset( $m[6] ) && '' !== $m[6] ? $m[6] : '00';
		$time    = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $m[1] . '-' . $m[2] . '-' . $m[3] . ' ' . $m[4] . ':' . $m[5] . ':' . $seconds, wp_timezone() );
		return false === $time ? null : $time->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	public static function utc_to_local( ?string $utc ): string {
		if ( null === $utc || '' === $utc ) {
			return '';
		}
		$time = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $utc, new \DateTimeZone( 'UTC' ) );
		return false === $time ? '' : $time->setTimezone( wp_timezone() )->format( 'Y-m-d\TH:i' );
	}

	private function settings( Course $course, array $in ): CourseSettings {
		$visibility = CourseVisibility::tryFrom( $in['visibility'] );
		$policy     = EnrolPolicy::tryFrom( $in['enrol_policy'] );
		$rule       = CompletionRule::tryFrom( $in['completion_rule'] );
		$percent    = $in['completion_percent'];
		return new CourseSettings(
			self::offered( $course->visibility, $visibility, self::VISIBILITIES ),
			self::offered( $course->enrol_policy, $policy, self::POLICIES ),
			self::offered( $course->completion_rule, $rule, self::RULES ),
			$percent >= 1 && $percent <= 100 ? $percent : $course->completion_percent,
			$in['sequential_present'] ? $in['sequential'] : null,
			$in['certificate']
		);
	}

	private static function points_input( $value ): ?int {
		if ( ! is_scalar( $value ) || '' === trim( (string) $value ) || ! is_numeric( $value ) ) {
			return null;
		}
		return max( 0, min( \RoosterLMS\Points\PointsService::MAX_POINTS, (int) $value ) );
	}

	private static function offered( \UnitEnum $stored, ?\UnitEnum $submitted, array $offered ): \UnitEnum {
		if ( null === $submitted || ! in_array( $stored, $offered, true ) || ! in_array( $submitted, $offered, true ) ) {
			return $stored;
		}
		return $submitted;
	}

	private function sections( int $course_id ): array {
		$out = array();
		foreach ( Services::curriculum_repo()->outline( $course_id )->sections as $section ) {
			$out[ $section->id ] = $section;
		}
		return $out;
	}

	private function items( int $course_id ): array {
		$out = array();
		foreach ( Services::curriculum_repo()->placements_of_course( $course_id ) as $placement ) {
			$out[ $placement->item->id ] = $placement;
		}
		return $out;
	}

	private function layout( int $course_id, array $in ): CurriculumLayout {
		$sections = $this->sections( $course_id );
		$order    = array();
		$index    = 0;
		foreach ( $sections as $id => $section ) {
			$order[ $id ] = array( isset( $in['sections'][ $id ] ) && $in['sections'][ $id ]['position'] > 0 ? $in['sections'][ $id ]['position'] : PHP_INT_MAX, $index++ );
		}
		uasort( $order, static fn( array $a, array $b ): int => $a <=> $b );
		$section_ids = array_keys( $order );
		$rank        = array_flip( $section_ids );

		$entries = array();
		$index   = 0;
		foreach ( $this->items( $course_id ) as $id => $placement ) {
			$section  = $placement->item->section_id;
			$position = PHP_INT_MAX;
			if ( isset( $in['items'][ $id ] ) ) {
				$wanted   = $in['items'][ $id ]['section'];
				$section  = 0 === $wanted ? null : ( isset( $sections[ $wanted ] ) ? $wanted : $section );
				$position = $in['items'][ $id ]['position'] > 0 ? $in['items'][ $id ]['position'] : PHP_INT_MAX;
			}
			$entries[] = array(
				'key'        => array( null === $section ? -1 : $rank[ $section ], $position, $index++ ),
				'item_id'    => $id,
				'section_id' => $section,
			);
		}
		usort( $entries, static fn( array $a, array $b ): int => $a['key'] <=> $b['key'] );
		$items = array();
		foreach ( $entries as $entry ) {
			$items[] = array(
				'item_id'    => $entry['item_id'],
				'section_id' => $entry['section_id'],
			);
		}
		return new CurriculumLayout( $section_ids, $items );
	}

	private function render_notices( int $post_id, Course $course, bool $editable ): void {
		$notices = array();
		if ( $post_id !== $course->home_post_id ) {
			$notices[] = array( 'info', __( 'Every language of this course shares one curriculum and these settings: changes here apply to all its translations.', 'rooster-lms' ) );
		}
		if ( ! $editable ) {
			$notices[] = array( 'warning', __( 'You can view but not change the settings and curriculum: they belong to every language of the course, and you cannot edit the course\'s main post.', 'rooster-lms' ) );
		}
		if ( Services::courses()->language_conflict( $post_id ) ) {
			$notices[] = array( 'warning', __( 'This post\'s language could not be recorded for the course, because another post already holds that language. Check the course\'s translations.', 'rooster-lms' ) );
		}
		if ( Services::courses()->translation_conflict( $post_id ) ) {
			$notices[] = array( 'warning', __( 'This post is linked as a translation of a post that belongs to a different course. The two courses are kept apart: progress and assignments are not merged.', 'rooster-lms' ) );
		}
		foreach ( $notices as $notice ) {
			printf( '<div class="notice notice-%1$s inline rooster-lms-box-notice"><p>%2$s</p></div>', esc_attr( $notice[0] ), esc_html( $notice[1] ) );
		}
	}

	private function render_settings( Course $course, bool $editable ): void {
		echo '<h3>' . esc_html__( 'Settings', 'rooster-lms' ) . '</h3>';
		$visibility = self::visibility_labels();
		$policies   = array(
			EnrolPolicy::GRANTED->value  => __( 'Assigned: an administrator or organisation manager assigns it', 'rooster-lms' ),
			EnrolPolicy::OPEN->value     => __( 'Open: learners enrol themselves', 'rooster-lms' ),
			EnrolPolicy::APPROVAL->value => __( 'On approval: learners ask to join, staff approve or reject', 'rooster-lms' ),
			EnrolPolicy::PURCHASE->value => class_exists( 'WooCommerce' ) ? __( 'Purchase: learners buy it (Sell box below)', 'rooster-lms' ) : __( 'Purchase (needs WooCommerce)', 'rooster-lms' ),
		);
		$rules      = array(
			CompletionRule::ALL_REQUIRED->value => __( 'All required lessons completed', 'rooster-lms' ),
			CompletionRule::PERCENT->value      => __( 'A percentage of the required lessons completed', 'rooster-lms' ),
			CompletionRule::FINAL_QUIZ->value   => __( 'Final quiz passed: the last required quiz of the course', 'rooster-lms' ),
		);
		$templates  = self::certificate_choices( $course->certificate_tpl_id );
		$template   = null === $course->certificate_tpl_id ? -1 : $course->certificate_tpl_id;
		if ( ! $editable ) {
			echo '<dl class="rooster-lms-settings-readonly">';
			printf( '<dt>%1$s</dt><dd>%2$s</dd>', esc_html__( 'Visibility', 'rooster-lms' ), esc_html( $visibility[ $course->visibility->value ] ) );
			printf( '<dt>%1$s</dt><dd>%2$s</dd>', esc_html__( 'Enrolment', 'rooster-lms' ), esc_html( $policies[ $course->enrol_policy->value ] ) );
			printf( '<dt>%1$s</dt><dd>%2$s</dd>', esc_html__( 'Completion', 'rooster-lms' ), esc_html( $rules[ $course->completion_rule->value ] ) );
			if ( CompletionRule::PERCENT === $course->completion_rule ) {
				printf( '<dt>%1$s</dt><dd>%2$s</dd>', esc_html__( 'Completion percentage', 'rooster-lms' ), esc_html( (string) $course->completion_percent ) );
			}
			printf( '<dt>%1$s</dt><dd>%2$s</dd>', esc_html__( 'Sequential', 'rooster-lms' ), esc_html( $course->sequential ? __( 'Yes', 'rooster-lms' ) : __( 'No', 'rooster-lms' ) ) );
			printf( '<dt>%1$s</dt><dd>%2$s</dd>', esc_html__( 'Certificate', 'rooster-lms' ), esc_html( $templates[ $template ] ?? '' ) );
			echo '</dl>';
			return;
		}
		$rows   = $this->select_row( 'visibility', __( 'Visibility', 'rooster-lms' ), $visibility, $course->visibility, self::VISIBILITIES );
		$rows  .= $this->select_row( 'enrol_policy', __( 'Enrolment', 'rooster-lms' ), $policies, $course->enrol_policy, self::POLICIES );
		$rows  .= $this->select_row( 'completion_rule', __( 'Completion', 'rooster-lms' ), $rules, $course->completion_rule, self::RULES );
		$rows  .= Field::row(
			__( 'Completion percentage', 'rooster-lms' ),
			sprintf(
				'<input type="number" id="rooster-lms-completion-percent" name="%1$s[completion_percent]" min="1" max="100" step="1" class="small-text" value="%2$d" aria-describedby="rooster-lms-completion-percent-help" />',
				esc_attr( self::FIELD ),
				(int) $course->completion_percent
			),
			__( 'Used by the percentage rule.', 'rooster-lms' ),
			array(
				'for'  => 'rooster-lms-completion-percent',
				'unit' => '%',
			)
		);
		$rows  .= Field::row(
			__( 'Sequential', 'rooster-lms' ),
			sprintf(
				'<input type="hidden" name="%1$s[sequential_present]" value="1" /><label><input type="checkbox" id="rooster-lms-sequential" name="%1$s[sequential]" value="1"%2$s /> %3$s</label>',
				esc_attr( self::FIELD ),
				checked( $course->sequential, true, false ),
				esc_html__( 'Each lesson or quiz opens only when the previous required one is completed', 'rooster-lms' )
			),
			'',
			array(
				'id'     => 'rooster-lms-sequential-row',
				'layout' => 'check',
			)
		);
		$select = sprintf( '<select id="%2$s" name="%1$s[certificate_tpl]" aria-describedby="rooster-lms-certificate-help">', esc_attr( self::FIELD ), esc_attr( self::CERTIFICATE_ID ) );
		foreach ( $templates as $value => $label ) {
			$select .= sprintf( '<option value="%1$d"%2$s>%3$s</option>', (int) $value, selected( $template, (int) $value, false ), esc_html( $label ) );
		}
		$help = esc_html__( 'Learners get a certificate with a verification code when they complete the course.', 'rooster-lms' );
		if ( current_user_can( 'edit_rooster_certificate_tpls' ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- the certificate template type's primitive (Core\Capabilities::POST_CAPABILITY_TYPES).
			$help .= ' <a href="' . esc_url( AdminModule::page_url( AdminModule::CERT_TEMPLATES_SLUG ) ) . '">' . esc_html__( 'Edit the templates', 'rooster-lms' ) . '</a>';
		}
		$tpl_type = get_post_type_object( PostTypes::CERTIFICATE_TPL );
		if ( null !== $tpl_type && current_user_can( (string) $tpl_type->cap->create_posts ) ) { // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- the template type's own create capability.
			$help .= ' · <a href="' . esc_url( Tables\CertTemplatesTable::new_url( \RoosterLMS\Certificates\CertTemplateKind::COURSE ) ) . '">' . esc_html__( 'New template', 'rooster-lms' ) . '</a>';
		}
		$rows .= Field::row(
			__( 'Certificate', 'rooster-lms' ),
			$select . '</select>',
			$help,
			array(
				'for'       => self::CERTIFICATE_ID,
				'help_html' => true,
				'help_id'   => 'rooster-lms-certificate-help',
			)
		);
		$rows .= self::points_rows( $course->id );
		echo wp_kses( '<div class="rooster-lms-fields">' . $rows . '</div>', Kses::admin() );
	}

	private static function points_rows( int $course_id ): string {
		if ( true !== \RoosterLMS\Core\Settings::get( 'points_enabled' ) ) {
			return '';
		}
		$own  = \RoosterLMS\Points\CoursePoints::of( $course_id );
		$rows = sprintf( '<input type="hidden" name="%1$s[points_present]" value="1" />', esc_attr( self::FIELD ) );
		$list = array(
			'certificate_points' => array( \RoosterLMS\Points\PointsEvent::CERTIFICATE_ISSUED, __( 'Points for this course’s certificate', 'rooster-lms' ) ),
			'attendance_points'  => array( \RoosterLMS\Points\PointsEvent::ATTENDANCE_CERTIFICATE, __( 'Points for each certificate of attendance', 'rooster-lms' ) ),
		);
		foreach ( $list as $name => $field ) {
			list( $event, $label ) = $field;
			$site                  = \RoosterLMS\Points\CoursePoints::site( $event );
			$id                    = 'rooster-lms-' . str_replace( '_', '-', $name );
			$help                  = null === $site
				? __( 'The site’s rule for these certificates is off: they earn no points.', 'rooster-lms' )
				/* translators: %s: number of points. */
				: sprintf( _n( 'Leave it blank for the site’s value, %s point.', 'Leave it blank for the site’s value, %s points.', $site, 'rooster-lms' ), \RoosterLMS\I18n\Format::number( $site ) );
			$rows                 .= Field::row(
				$label,
				sprintf(
					'<input type="number" id="%1$s" name="%2$s[%3$s]" min="0" max="%4$d" step="1" class="small-text" value="%5$s" aria-describedby="%1$s-help" />',
					esc_attr( $id ),
					esc_attr( self::FIELD ),
					esc_attr( $name ),
					\RoosterLMS\Points\PointsService::MAX_POINTS,
					esc_attr( null === $own[ $event->value ] ? '' : (string) $own[ $event->value ] )
				),
				$help,
				array(
					'for'     => $id,
					'help_id' => $id . '-help',
				)
			);
		}
		return $rows;
	}

	private static function certificate_choices( ?int $current ): array {
		$out = array(
			-1 => __( 'No certificate', 'rooster-lms' ),
			0  => __( 'Built-in certificate', 'rooster-lms' ),
		);
		foreach ( Services::cert_templates()->choices( \RoosterLMS\Certificates\CertTemplateKind::COURSE, Switcher::current(), self::TEMPLATE_LIMIT ) as $id => $title ) {
			$out[ (int) $id ] = $title;
		}
		if ( null !== $current && $current > 0 && ! isset( $out[ $current ] ) ) {
			/* translators: %d: template post ID. */
			$out[ $current ] = sprintf( __( 'Template #%d (not published or deleted)', 'rooster-lms' ), $current );
		}
		return $out;
	}

	private function render_prerequisites( Course $course, bool $editable ): void {
		$list   = Services::prerequisite_repo()->for_courses( array( $course->id ) )[ $course->id ] ?? array();
		$ids    = array_map( static fn( Prerequisite $p ): int => $p->requires_course_id, $list );
		$titles = Services::posts()->titles( ObjectType::COURSE, $ids, Switcher::current() );
		echo '<h3 id="' . esc_attr( self::PREREQS_ID ) . '">' . esc_html__( 'Prerequisites', 'rooster-lms' ) . '</h3>';
		echo '<p class="description">' . esc_html__( 'Learners open this course only after finishing every course listed here (their current round of it). Learners who completed this course stay unlocked.', 'rooster-lms' ) . '</p>';
		$cycle = Services::prerequisite_paths()->cycle_through( $course->id );
		if ( array() !== $cycle ) {
			$names = Services::posts()->titles( ObjectType::COURSE, $cycle, Switcher::current() );
			$chain = implode( ' → ', array_map( static fn( int $id ): string => (string) ( $names[ $id ]['title'] ?? '' ), $cycle ) );
			/* translators: %s: the courses of the cycle, as "A → B → A". */
			echo '<div class="notice notice-warning inline rooster-lms-prereq-cycle"><p>' . esc_html( sprintf( __( 'This course is part of a prerequisite cycle: %s. Learners cannot unlock it. Remove one of these prerequisites.', 'rooster-lms' ), $chain ) ) . '</p></div>';
		}
		if ( ! $editable ) {
			if ( array() === $list ) {
				echo '<p class="rooster-lms-muted">' . esc_html__( 'None', 'rooster-lms' ) . '</p>';
				return;
			}
			echo '<ul class="rooster-lms-prereqs-readonly">';
			foreach ( $list as $p ) {
				echo '<li>' . esc_html( ( $titles[ $p->requires_course_id ]['title'] ?? '' ) . ' — ' . self::prereq_rule_text( $p ) ) . '</li>';
			}
			echo '</ul>';
			return;
		}
		echo '<input type="hidden" name="' . esc_attr( self::FIELD ) . '[prereqs_present]" value="1" />';
		if ( array() !== $list ) {
			$rows = '';
			foreach ( $list as $p ) {
				$base  = self::FIELD . '[prereqs][' . $p->requires_course_id . ']';
				$rows .= '<tr data-requires="' . esc_attr( (string) $p->requires_course_id ) . '"><td>' . esc_html( $titles[ $p->requires_course_id ]['title'] ?? '' ) . '</td><td>';
				$rows .= self::prereq_rule_select( $base . '[rule]', $p->rule );
				$rows .= sprintf(
					'</td><td><input type="number" name="%1$s[min]" value="%2$d" min="1" max="100" step="1" class="small-text" aria-label="%3$s" /> %%</td>',
					esc_attr( $base ),
					(int) $p->min_percent,
					esc_attr__( 'Minimum progress in percent (the progress rule)', 'rooster-lms' )
				);
				$rows .= sprintf( '<td><input type="checkbox" name="%1$s[remove]" value="1" aria-label="%2$s" /></td></tr>', esc_attr( $base ), esc_attr__( 'Remove this prerequisite', 'rooster-lms' ) );
			}
			DataTable::display_bare( array( __( 'Required course', 'rooster-lms' ), __( 'Counts as done when', 'rooster-lms' ), __( 'Minimum progress', 'rooster-lms' ), __( 'Remove', 'rooster-lms' ) ), $rows, 'rooster-lms-prereqs', __( 'Prerequisites of this course', 'rooster-lms' ) );
		}
		$choices = self::course_choices( $course->id, $ids );
		if ( array() === $choices ) {
			echo '<p class="rooster-lms-muted">' . esc_html__( 'No other active course can be added.', 'rooster-lms' ) . '</p>';
			return;
		}
		echo '<p><label for="rooster-lms-prereq-add">' . esc_html__( 'Add a prerequisite', 'rooster-lms' ) . '</label> ';
		echo '<select id="rooster-lms-prereq-add" name="' . esc_attr( self::FIELD ) . '[prereq_add]"><option value="0">' . esc_html__( '— Choose a course —', 'rooster-lms' ) . '</option>';
		foreach ( $choices as $id => $title ) {
			echo '<option value="' . esc_attr( (string) $id ) . '">' . esc_html( $title ) . '</option>';
		}
		echo '</select> ';
		echo wp_kses( self::prereq_rule_select( self::FIELD . '[prereq_add_rule]', PrereqRule::COMPLETED ), Kses::admin() );
		printf(
			' <input type="number" name="%1$s[prereq_add_min]" value="100" min="1" max="100" step="1" class="small-text" aria-label="%2$s" /> %%</p>',
			esc_attr( self::FIELD ),
			esc_attr__( 'Minimum progress in percent (the progress rule)', 'rooster-lms' )
		);
	}

	private static function prereq_rule_select( string $name, PrereqRule $current ): string {
		return sprintf( '<select name="%1$s" aria-label="%2$s">', esc_attr( $name ), esc_attr__( 'Counts as done when', 'rooster-lms' ) )
			. sprintf( '<option value="%1$d"%2$s>%3$s</option>', (int) PrereqRule::COMPLETED->value, selected( PrereqRule::COMPLETED === $current, true, false ), esc_html__( 'Completed', 'rooster-lms' ) )
			. sprintf( '<option value="%1$d"%2$s>%3$s</option>', (int) PrereqRule::PERCENT->value, selected( PrereqRule::PERCENT === $current, true, false ), esc_html__( 'Progress reaches the minimum', 'rooster-lms' ) )
			. '</select>';
	}

	private static function prereq_rule_text( Prerequisite $p ): string {
		return PrereqRule::PERCENT === $p->rule
			/* translators: %s: percentage. */
			? sprintf( __( 'progress at least %s', 'rooster-lms' ), Format::percent( $p->min_percent ) )
			: __( 'completed', 'rooster-lms' );
	}

	private static function course_choices( int $course_id, array $exclude ): array {
		$ids     = array_values( array_diff( Services::course_repo()->active_ids( self::COURSE_LIMIT ), array_merge( array( $course_id ), $exclude ) ) );
		$courses = Services::course_repo()->get_many( $ids );
		$homes   = array();
		foreach ( $courses as $course ) {
			$homes[] = $course->home_post_id;
		}
		if ( array() !== $homes ) {
			_prime_post_caches( $homes, false, false );
		}
		$readable = array();
		foreach ( $courses as $course ) {
			if ( current_user_can( 'read_post', $course->home_post_id ) ) {
				$readable[] = $course->id;
			}
		}
		$out = array();
		foreach ( Services::posts()->titles( ObjectType::COURSE, $readable, Switcher::current() ) as $id => $entry ) {
			$out[ (int) $id ] = $entry['title'];
		}
		return Fold::sort_titles( $out );
	}

	private function render_staff( Course $course, bool $editable ): void {
		$staff = Services::course_staff()->for_course( $course->id );
		if ( array() !== $staff ) {
			cache_users( array_keys( $staff ) );
		}
		echo '<h3>' . esc_html__( 'Course staff', 'rooster-lms' ) . '</h3>';
		echo '<p class="description">' . esc_html__( 'Course staff grade the essays of this course\'s quizzes (Rooster LMS → Grading).', 'rooster-lms' ) . '</p>';
		if ( ! $editable ) {
			$names = array();
			foreach ( $staff as $user_id => $role ) {
				$names[] = self::user_name( $user_id ) . ' (' . $role->label() . ')';
			}
			echo '<p>' . esc_html( array() === $names ? __( 'None', 'rooster-lms' ) : implode( ', ', $names ) ) . '</p>';
			return;
		}
		if ( array() !== $staff ) {
			$rows = '';
			foreach ( $staff as $user_id => $role ) {
				$base  = self::FIELD . '[staff][' . $user_id . ']';
				$rows .= '<tr data-user="' . esc_attr( (string) $user_id ) . '"><td>' . esc_html( self::user_name( $user_id ) ) . '</td><td>';
				$rows .= self::staff_role_select( $base . '[role]', $role );
				$rows .= sprintf( '</td><td><input type="checkbox" name="%1$s[remove]" value="1" aria-label="%2$s" /></td></tr>', esc_attr( $base ), esc_attr__( 'Remove from the course staff', 'rooster-lms' ) );
			}
			DataTable::display_bare( array( __( 'Name', 'rooster-lms' ), __( 'Role', 'rooster-lms' ), __( 'Remove', 'rooster-lms' ) ), $rows, 'rooster-lms-staff', __( 'Staff of this course', 'rooster-lms' ) );
		}
		printf(
			'<p><label for="rooster-lms-staff-add">%1$s</label> <input type="text" id="rooster-lms-staff-add" name="%2$s[staff_add]" class="regular-text" autocomplete="off" placeholder="%3$s" /> ',
			esc_html__( 'Add staff', 'rooster-lms' ),
			esc_attr( self::FIELD ),
			esc_attr__( 'Exact username or e-mail address', 'rooster-lms' )
		);
		echo wp_kses( self::staff_role_select( self::FIELD . '[staff_add_role]', StaffRole::GRADER ), Kses::admin() );
		echo '</p>';
	}

	private static function staff_role_select( string $name, StaffRole $current ): string {
		$html = sprintf( '<select name="%1$s" aria-label="%2$s">', esc_attr( $name ), esc_attr__( 'Role', 'rooster-lms' ) );
		foreach ( StaffRole::cases() as $role ) {
			$html .= sprintf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $role->slug() ), selected( $role === $current, true, false ), esc_html( $role->label() ) );
		}
		return $html . '</select>';
	}

	private static function user_name( int $user_id ): string {
		$user = Users::get( $user_id );
		/* translators: %d: user ID. */
		return null === $user ? sprintf( __( 'Unknown user #%d', 'rooster-lms' ), $user_id ) : $user->display_name . ' (' . $user->user_login . ')';
	}

	private function select_row( string $name, string $label, array $options, \BackedEnum $current, array $offered ): string {
		$locked = ! in_array( $current, $offered, true );
		$id     = 'rooster-lms-' . str_replace( '_', '-', $name );
		$values = array_map( static fn( \BackedEnum $option ): int => (int) $option->value, $offered );
		$select = sprintf( '<select id="%1$s" name="%2$s[%3$s]"%4$s%5$s>', esc_attr( $id ), esc_attr( self::FIELD ), esc_attr( $name ), disabled( $locked, true, false ), $locked ? ' aria-describedby="' . esc_attr( $id . '-help' ) . '"' : '' );
		foreach ( $options as $value => $text ) {
			$select .= sprintf(
				'<option value="%1$d"%2$s%3$s>%4$s</option>',
				(int) $value,
				selected( (int) $current->value, (int) $value, false ),
				disabled( ! in_array( (int) $value, $values, true ), true, false ),
				esc_html( $text )
			);
		}
		return Field::row( $label, $select . '</select>', $locked ? __( 'Set outside this screen; kept as it is.', 'rooster-lms' ) : '', array( 'for' => $id ) );
	}

	private static function section_titles( array $sections, string $lang ): array {
		$titles = array();
		foreach ( $sections as $section ) {
			$titles[ $section->id ] = $section->title;
		}
		return array() === $titles ? array() : Services::strings()->translate_many( TextObject::SECTION, $titles, $lang );
	}

	private function render_sections( array $sections, bool $editable ): void {
		echo '<h3>' . esc_html__( 'Sections', 'rooster-lms' ) . '</h3>';
		if ( array() === $sections ) {
			echo '<p class="rooster-lms-muted">' . esc_html__( 'No sections yet.', 'rooster-lms' ) . '</p>';
		} elseif ( ! $editable ) {
			echo '<ol class="rooster-lms-sections-readonly">';
			foreach ( $sections as $section ) {
				echo '<li>' . esc_html( $section->title ) . '</li>';
			}
			echo '</ol>';
		} else {
			$shown = NameFields::edits_stored() ? array() : self::section_titles( $sections, NameFields::language() );
			echo wp_kses( NameFields::hidden(), Kses::admin() );
			$rows = '';
			foreach ( $sections as $i => $section ) {
				$base  = self::FIELD . '[sections][' . $section->id . ']';
				$rows .= sprintf(
					'<tr><td><label class="screen-reader-text" for="rooster-lms-section-%1$d">%2$s</label><input type="text" id="rooster-lms-section-%1$d" name="%3$s[title]" value="%4$s" maxlength="255" class="widefat" /></td>',
					(int) $section->id,
					esc_html__( 'Section title', 'rooster-lms' ),
					esc_attr( $base ),
					esc_attr( $shown[ $section->id ] ?? $section->title )
				);
				$rows .= sprintf(
					'<td><input type="number" name="%1$s[position]" value="%2$d" min="1" step="1" class="small-text" aria-label="%3$s" /></td>',
					esc_attr( $base ),
					(int) $i + 1,
					esc_attr__( 'Section position', 'rooster-lms' )
				);
				$rows .= sprintf(
					'<td><label><input type="checkbox" name="%1$s[remove]" value="1" /> <span class="screen-reader-text">%2$s</span></label></td></tr>',
					esc_attr( $base ),
					esc_html__( 'Remove section (its lessons stay, without a section)', 'rooster-lms' )
				);
			}
			DataTable::display_bare( array( __( 'Title', 'rooster-lms' ), __( 'Position', 'rooster-lms' ), __( 'Remove', 'rooster-lms' ) ), $rows, 'rooster-lms-sections', __( 'Sections of this course', 'rooster-lms' ) );
		}
		if ( $editable ) {
			printf(
				'<p><label for="rooster-lms-new-section">%1$s</label> <input type="text" id="rooster-lms-new-section" name="%2$s[new_section]" maxlength="255" class="regular-text" /></p>',
				esc_html__( 'New section', 'rooster-lms' ),
				esc_attr( self::FIELD )
			);
		}
	}

	private function render_items( array $items, array $sections, array $titles, bool $editable, array $quiz = array(), bool $sequential = false, array $modes = array() ): void {
		echo '<h3>' . esc_html__( 'Lessons and quizzes', 'rooster-lms' ) . '</h3>';
		if ( $editable ) {
			echo '<p class="description rooster-lms-add-tip">' . esc_html__( 'Tip: you can also add a quiz or lesson to courses from its own editor (Courses box).', 'rooster-lms' ) . '</p>';
		}
		if ( array() === $items ) {
			echo '<p class="rooster-lms-muted">' . esc_html__( 'No lessons in this course yet.', 'rooster-lms' ) . '</p>';
			return;
		}
		if ( $sequential ) {
			echo '<p class="description">' . esc_html__( 'The course is sequential: every item also waits for the previous required one.', 'rooster-lms' ) . '</p>';
		}
		$names = array();
		foreach ( $sections as $section ) {
			$names[ $section->id ] = $section->title;
		}
		$heads = array( __( 'Lesson', 'rooster-lms' ), __( 'Section', 'rooster-lms' ), __( 'Position', 'rooster-lms' ), __( 'Required', 'rooster-lms' ), __( 'Preview', 'rooster-lms' ), __( 'Opens', 'rooster-lms' ), __( 'Completes when', 'rooster-lms' ) );
		if ( $editable ) {
			$heads[] = __( 'Remove', 'rooster-lms' );
		}
		$rows = '';
		foreach ( $items as $placement ) {
			$item  = $placement->item;
			$title = $titles[ $item->unit_id ] ?? array(
				'title'   => '',
				'post_id' => 0,
			);
			$label = esc_html( $title['title'] );
			if ( $title['post_id'] > 0 && current_user_can( 'edit_post', $title['post_id'] ) ) {
				$label = '<a href="' . esc_url( (string) get_edit_post_link( $title['post_id'] ) ) . '">' . $label . '</a>';
			}
			$is_quiz = ! empty( $quiz[ $item->unit_id ] );
			if ( $is_quiz ) {
				$label .= ' <span class="rooster-lms-badge">' . esc_html__( 'Quiz', 'rooster-lms' ) . '</span>';
			}
			if ( isset( $this->live_units[ $item->unit_id ] ) ) {
				$label .= ' <span class="rooster-lms-badge">' . esc_html__( 'Live session', 'rooster-lms' ) . '</span>';
			} elseif ( $editable && ! $is_quiz && $this->live_course > 0 ) {
				$label .= '<br /><a class="rooster-lms-live-add-activity" href="' . esc_url(
					LivePage::new_url(
						array(
							'placement'   => 'activity',
							'course'      => $this->live_course,
							'unit'        => $item->unit_id,
							'return_post' => $this->screen_post,
						)
					)
				) . '">' . esc_html__( 'Add live activity', 'rooster-lms' ) . '</a>';
			}
			if ( ObjectState::ACTIVE !== $placement->unit_state ) {
				$label .= ' <span class="rooster-lms-muted">' . esc_html( self::unit_state_note( $placement->unit_state ) ) . '</span>';
			}
			$rows .= '<tr data-item="' . esc_attr( (string) $item->id ) . '"' . ( $is_quiz ? ' data-quiz="1"' : '' ) . '><td>' . wp_kses( $label, Kses::admin() ) . '</td>';
			if ( ! $editable ) {
				$rows .= sprintf(
					'<td>%1$s</td><td>%2$d</td><td>%3$s</td><td>%4$s</td><td>%5$s</td><td>%6$s</td></tr>',
					esc_html( null === $item->section_id ? __( 'No section', 'rooster-lms' ) : ( $names[ $item->section_id ] ?? '' ) ),
					(int) $item->position,
					esc_html( $item->is_required ? __( 'Yes', 'rooster-lms' ) : __( 'No', 'rooster-lms' ) ),
					esc_html( $item->is_preview ? __( 'Yes', 'rooster-lms' ) : __( 'No', 'rooster-lms' ) ),
					esc_html( self::unlock_text( $item->rules ) ),
					esc_html( $is_quiz ? self::completion_text( $item->rules->quiz_completion, $modes[ $item->unit_id ] ?? QuizMode::GRADED ) : '—' )
				);
				continue;
			}
			$base  = self::FIELD . '[items][' . $item->id . ']';
			$rows .= '<td><select name="' . esc_attr( $base . '[section]' ) . '" aria-label="' . esc_attr__( 'Section', 'rooster-lms' ) . '">';
			$rows .= '<option value="0"' . selected( null, $item->section_id, false ) . '>' . esc_html__( 'No section', 'rooster-lms' ) . '</option>';
			foreach ( $sections as $section ) {
				$rows .= '<option value="' . esc_attr( (string) $section->id ) . '"' . selected( $section->id, (int) $item->section_id, false ) . '>' . esc_html( $section->title ) . '</option>';
			}
			$rows .= '</select></td>';
			$rows .= sprintf(
				'<td><input type="number" name="%1$s[position]" value="%2$d" min="1" step="1" class="small-text" aria-label="%3$s" /></td>',
				esc_attr( $base ),
				(int) $item->position,
				esc_attr__( 'Position in its section', 'rooster-lms' )
			);
			$rows .= sprintf(
				'<td><input type="checkbox" name="%1$s[required]" value="1"%2$s aria-label="%3$s" /></td>',
				esc_attr( $base ),
				checked( $item->is_required, true, false ),
				esc_attr__( 'Required for completion', 'rooster-lms' )
			);
			$rows .= sprintf(
				'<td><input type="checkbox" name="%1$s[preview]" value="1"%2$s aria-label="%3$s" /></td>',
				esc_attr( $base ),
				checked( $item->is_preview, true, false ),
				esc_attr__( 'Free preview', 'rooster-lms' )
			);
			$rows .= self::rules_cells( $base, $item->rules, $is_quiz, $modes[ $item->unit_id ] ?? QuizMode::GRADED );
			$rows .= sprintf(
				'<td><input type="checkbox" name="%1$s[remove]" value="1" aria-label="%2$s" /></td></tr>',
				esc_attr( $base ),
				esc_attr__( 'Remove from the course (progress is kept)', 'rooster-lms' )
			);
		}
		DataTable::display_bare( $heads, $rows, 'rooster-lms-items', __( 'Lessons and quizzes of this course', 'rooster-lms' ) );
	}

	private static function rules_cells( string $base, ItemRules $rules, bool $is_quiz, QuizMode $mode = QuizMode::GRADED ): string {
		$labels = array(
			UnlockRule::NONE->value                 => __( 'At once', 'rooster-lms' ),
			UnlockRule::AFTER_PREVIOUS->value       => __( 'After the previous item', 'rooster-lms' ),
			UnlockRule::DAYS_AFTER_ENROLMENT->value => __( 'Days after enrolment', 'rooster-lms' ),
			UnlockRule::ON_DATE->value              => __( 'On a date', 'rooster-lms' ),
		);
		$html   = '<td class="rooster-lms-unlock"><select name="' . esc_attr( $base . '[unlock]' ) . '" aria-label="' . esc_attr__( 'When the item opens', 'rooster-lms' ) . '">';
		foreach ( $labels as $value => $text ) {
			$html .= '<option value="' . esc_attr( (string) $value ) . '"' . selected( $rules->unlock->value, $value, false ) . '>' . esc_html( $text ) . '</option>';
		}
		$html .= '</select>';
		$html .= sprintf(
			' <input type="number" name="%1$s[unlock_days]" value="%2$s" min="0" max="65535" step="1" class="small-text" aria-label="%3$s" />',
			esc_attr( $base ),
			esc_attr( null === $rules->days ? '' : (string) $rules->days ),
			esc_attr__( 'Days after enrolment', 'rooster-lms' )
		);
		$html .= sprintf(
			' <input type="datetime-local" name="%1$s[unlock_at]" value="%2$s" aria-label="%3$s" />',
			esc_attr( $base ),
			esc_attr( self::utc_to_local( $rules->at ) ),
			/* translators: %s: the site's time zone. */
			esc_attr( sprintf( __( 'Opening date and time (%s)', 'rooster-lms' ), wp_timezone_string() ) )
		);
		$html .= '</td><td>';
		if ( $is_quiz && $mode->completes_on_submit() ) {
			$html .= '<select disabled="disabled" aria-label="' . esc_attr__( 'What completes the quiz', 'rooster-lms' ) . '" aria-describedby="' . esc_attr( 'rooster-lms-mode-' . md5( $base ) ) . '"><option>' . esc_html( self::completion_text( QuizCompletion::ATTEMPT ) ) . '</option></select>';
			$html .= '<p class="description" id="' . esc_attr( 'rooster-lms-mode-' . md5( $base ) ) . '">' . esc_html__( 'Practice and survey quizzes complete when an attempt is submitted.', 'rooster-lms' ) . '</p>';
		} elseif ( $is_quiz ) {
			$html .= '<select name="' . esc_attr( $base . '[quiz_completion]' ) . '" aria-label="' . esc_attr__( 'What completes the quiz', 'rooster-lms' ) . '">';
			foreach ( QuizCompletion::cases() as $case ) {
				$html .= '<option value="' . esc_attr( (string) $case->value ) . '"' . selected( $rules->quiz_completion === $case, true, false ) . '>' . esc_html( self::completion_text( $case ) ) . '</option>';
			}
			$html .= '</select>';
		} else {
			$html .= '<span aria-hidden="true">—</span>';
		}
		return $html . '</td>';
	}

	public static function unlock_text( ItemRules $rules ): string {
		return match ( $rules->unlock ) {
			UnlockRule::AFTER_PREVIOUS => __( 'After the previous item', 'rooster-lms' ),
			/* translators: %s: number of days. */
			UnlockRule::DAYS_AFTER_ENROLMENT => sprintf( _n( '%s day after enrolment', '%s days after enrolment', (int) $rules->days, 'rooster-lms' ), number_format_i18n( (int) $rules->days ) ),
			/* translators: %s: date and time. */
			UnlockRule::ON_DATE => sprintf( __( 'On %s', 'rooster-lms' ), Format::datetime( $rules->at ) ),
			default => __( 'At once', 'rooster-lms' ),
		};
	}

	public static function completion_text( QuizCompletion $c, QuizMode $mode = QuizMode::GRADED ): string {
		return QuizCompletion::ATTEMPT === $c || $mode->completes_on_submit() ? __( 'An attempt is submitted', 'rooster-lms' ) : __( 'The quiz is passed', 'rooster-lms' );
	}

	private static function render_reevaluations( array $modes, array $titles ): void {
		foreach ( array_keys( $modes ) as $unit_id ) {
			$pending = Services::reevaluations()->pending( (int) $unit_id );
			if ( ! ReevaluatePage::has_pending( $pending ) ) {
				continue;
			}
			$home = (int) ( $titles[ $unit_id ]['post_id'] ?? 0 );
			echo '<div class="notice notice-info inline rooster-lms-box-notice rooster-lms-reeval-notice" data-quiz="' . esc_attr( (string) $unit_id ) . '"><p>' . esc_html(
				sprintf(
					/* translators: %s: quiz title. */
					__( '%s: earlier attempts keep their results under the rules they were graded with.', 'rooster-lms' ),
					(string) ( $titles[ $unit_id ]['title'] ?? '' )
				)
			) . '</p>';
			echo wp_kses( ReevaluatePage::pending_html( $pending ), Kses::admin() );
			if ( $home > 0 && current_user_can( 'edit_post', $home ) ) {
				echo '<p><a href="' . esc_url( QuizVersions::reevaluate_url( (int) $unit_id ) ) . '">' . esc_html__( 'Re-evaluate…', 'rooster-lms' ) . '</a></p>';
			}
			echo '</div>';
		}
	}

	private function render_add( array $sections, array $choices ): void {
		echo '<h3>' . esc_html__( 'Add lessons and quizzes', 'rooster-lms' ) . '</h3>';
		$new   = array(
			PostTypes::LESSON => __( 'New lesson in this course', 'rooster-lms' ),
			PostTypes::QUIZ   => __( 'New quiz in this course', 'rooster-lms' ),
		);
		$links = '';
		foreach ( $new as $post_type => $label ) {
			$object = get_post_type_object( $post_type );
			if ( $this->live_course > 0 && null !== $object && current_user_can( (string) $object->cap->create_posts ) ) { // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- the post type's own create capability.
				$links .= \RoosterLMS\UI\Ui::button( $label, 'secondary', array( 'href' => Connections\CourseConnections::new_unit_url( $post_type, $this->live_course ) ) ) . ' ';
			}
		}
		if ( '' !== $links ) {
			echo '<p class="rooster-lms-course-box__new">' . wp_kses( $links, Kses::admin() ) . '</p>';
		}
		$count = count( $choices['lessons'] ) + count( $choices['quizzes'] );
		if ( 0 === $count ) {
			echo '<p class="rooster-lms-muted">' . esc_html__( 'No other lessons or quizzes you can edit.', 'rooster-lms' ) . '</p>';
			return;
		}
		echo '<p><label for="rooster-lms-add-lessons" class="screen-reader-text">' . esc_html__( 'Lessons and quizzes to add', 'rooster-lms' ) . '</label>';
		echo '<select id="rooster-lms-add-lessons" name="' . esc_attr( self::FIELD ) . '[add_lessons][]" multiple size="' . esc_attr( (string) min( 10, max( 4, $count + 2 ) ) ) . '" class="rooster-lms-multiselect" data-placeholder="' . esc_attr__( 'Search lessons and quizzes…', 'rooster-lms' ) . '">';
		$groups = array(
			'lessons' => __( 'Lessons', 'rooster-lms' ),
			'quizzes' => __( 'Quizzes', 'rooster-lms' ),
		);
		foreach ( $groups as $group => $label ) {
			if ( array() === $choices[ $group ] ) {
				continue;
			}
			echo '<optgroup label="' . esc_attr( $label ) . '">';
			foreach ( $choices[ $group ] as $post_id => $title ) {
				echo '<option value="' . esc_attr( (string) $post_id ) . '">' . esc_html( $title ) . '</option>';
			}
			echo '</optgroup>';
		}
		echo '</select></p>';
		$last = array() === $sections ? 0 : end( $sections )->id;
		echo '<p><label for="rooster-lms-add-to">' . esc_html__( 'Add them to', 'rooster-lms' ) . '</label> ';
		echo '<select id="rooster-lms-add-to" name="' . esc_attr( self::FIELD ) . '[add_to]">';
		echo '<option value="0"' . selected( 0, $last, false ) . '>' . esc_html__( 'No section', 'rooster-lms' ) . '</option>';
		foreach ( $sections as $section ) {
			echo '<option value="' . esc_attr( (string) $section->id ) . '"' . selected( $section->id, $last, false ) . '>' . esc_html( $section->title ) . '</option>';
		}
		echo '<option value="new">' . esc_html__( 'The new section above', 'rooster-lms' ) . '</option>';
		echo '</select></p>';
	}

	public static function visibility_labels(): array {
		return array(
			CourseVisibility::PUBLIC->value    => __( 'Public: anyone can see the course', 'rooster-lms' ),
			CourseVisibility::ORG_ONLY->value  => true === Settings::get( 'org_catalogue_listing' )
				? __( 'Organisation only: open to members of organisations whose catalogue has it; listed to every member', 'rooster-lms' )
				: __( 'Organisation only: open to members of organisations whose catalogue has it; listed to the learners it is assigned to', 'rooster-lms' ),
			CourseVisibility::LINK_ONLY->value => __( 'Link only: not listed; anyone with the link can open it', 'rooster-lms' ),
		);
	}

	private static function unit_titles( array $unit_ids, array $homes ): array {
		$out = Services::posts()->titles( ObjectType::UNIT, $unit_ids, \RoosterLMS\I18n\Names::display_language() );
		foreach ( $out as $unit_id => $entry ) {
			$home = $homes[ $unit_id ] ?? 0;
			if ( 0 === $entry['post_id'] && $home > 0 && get_post( $home ) instanceof \WP_Post ) {
				$out[ $unit_id ] = array(
					'title'   => self::post_title( $home ),
					'post_id' => $home,
				);
			}
		}
		return $out;
	}

	private static function unit_choices( array $placed_unit_ids ): array {
		return array(
			'lessons' => self::post_choices( PostTypes::LESSON, 'edit_others_rooster_lessons', $placed_unit_ids ),
			'quizzes' => self::post_choices( PostTypes::QUIZ, 'edit_others_rooster_quizzes', $placed_unit_ids ),
		);
	}

	private static function post_choices( string $post_type, string $others_cap, array $placed_unit_ids ): array {
		$args = array(
			'post_type'              => $post_type,
			'post_status'            => array( 'publish', 'draft', 'pending' ),
			'posts_per_page'         => self::LESSON_LIMIT,
			'orderby'                => array(
				'date' => 'DESC',
				'ID'   => 'DESC',
			),
			'no_found_rows'          => true,
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
			'suppress_filters'       => false,
		);
		if ( ! current_user_can( $others_cap ) ) { // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- a Rooster post-type capability (Core\Capabilities::post_type_capabilities()).
			$args['author'] = get_current_user_id();
		}
		$posts  = get_posts( $args );
		$ids    = array_map( static fn( \WP_Post $p ): int => (int) $p->ID, $posts );
		$units  = array() === $ids ? array() : Services::unit_repo()->ids_for_posts( $ids );
		$shown  = array() === $units ? array() : Services::posts()->titles( ObjectType::UNIT, array_values( array_unique( $units ) ), \RoosterLMS\I18n\Names::display_language() );
		$placed = array_flip( $placed_unit_ids );
		$seen   = array();
		$out    = array();
		foreach ( $posts as $post ) {
			$unit = $units[ $post->ID ] ?? 0;
			if ( ( $unit > 0 && ( isset( $placed[ $unit ] ) || isset( $seen[ $unit ] ) ) ) || ! current_user_can( 'edit_post', $post->ID ) ) {
				continue;
			}
			if ( $unit > 0 ) {
				$seen[ $unit ] = true;
				$post_id       = (int) ( $shown[ $unit ]['post_id'] ?? 0 );
				if ( $post_id > 0 && current_user_can( 'edit_post', $post_id ) ) {
					$out[ $post_id ] = (string) $shown[ $unit ]['title'];
					continue;
				}
			}
			$out[ (int) $post->ID ] = self::post_title( (int) $post->ID );
		}
		return Fold::sort_titles( $out );
	}

	private static function post_title( int $post_id ): string {
		$title = wp_strip_all_tags( Services::posts()->title( $post_id ) );
		return '' !== trim( $title ) ? $title : __( '(no title)', 'rooster-lms' );
	}

	private static function unit_state_note( ObjectState $state ): string {
		return match ( $state ) {
			ObjectState::TRASHED => __( '(in the bin: hidden and not counted)', 'rooster-lms' ),
			ObjectState::ARCHIVED => __( '(archived: hidden and not counted)', 'rooster-lms' ),
			default => __( '(not published: hidden and not counted)', 'rooster-lms' ),
		};
	}
}

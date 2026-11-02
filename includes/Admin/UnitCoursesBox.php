<?php

namespace RoosterLMS\Admin;

use RoosterLMS\Assessment\QuizMode;
use RoosterLMS\Content\ObjectState;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Content\Unit;
use RoosterLMS\Content\UnitType;
use RoosterLMS\Data\DbError;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Fold;
use RoosterLMS\I18n\Providers;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Kses;

defined( 'ABSPATH' ) || exit;

final class UnitCoursesBox {

	public const ID = 'rooster-lms-lesson-courses';

	public const SECTION_ID = 'rooster-lms-unit-courses';

	public const NONCE_FIELD = 'rooster_lms_courses_nonce';

	public const FIELD = 'rooster_lms_courses';

	public const COURSE_LIMIT = 200;

	public const SCRIPT = 'rooster-lms-unit-courses';

	public const LAST_SECTION = 'last';

	public const COURSE_ARG = 'rooster_lms_course';

	public const SECTION_ARG = 'rooster_lms_section';

	private array $notices = array();

	private array $done = array();

	public static function nonce_action( int $post_id ): string {
		return 'rooster_lms_courses_' . $post_id;
	}

	public function add(): void {
		add_meta_box( self::ID, __( 'Courses', 'rooster-lms' ), array( $this, 'render' ), PostTypes::LESSON, 'normal', 'high' );
	}

	public function notice( int $post_id ): string {
		return $this->notices[ $post_id ] ?? '';
	}

	public function redirect_location( $location, $post_id = 0 ): string {
		$location = is_string( $location ) ? $location : '';
		$key      = $this->notice( (int) $post_id );
		return '' === $key || '' === $location ? $location : Notices::url( $location, $key );
	}

	public function render( $post ): void {
		if ( $post instanceof \WP_Post ) {
			self::section( $post, false );
		}
	}

	private static function unit( int $post_id ): ?Unit {
		$unit_id = Services::unit_repo()->id_for_post( $post_id );
		return $unit_id > 0 ? ( Services::unit_repo()->get_many( array( $unit_id ) )[ $unit_id ] ?? null ) : null;
	}

	private static function editable( \WP_Post $post, ?Unit $unit ): bool {
		$home = null === $unit ? (int) $post->ID : (int) $unit->home_post_id;
		return $home === (int) $post->ID && 'trash' !== $post->post_status && current_user_can( 'edit_post', $home );
	}

	public static function section( \WP_Post $post, bool $heading ): void {
		$is_quiz  = PostTypes::QUIZ === $post->post_type;
		$unit     = self::unit( (int) $post->ID );
		$editable = self::editable( $post, $unit );
		$rows     = null === $unit ? array() : Services::curriculum_repo()->placements_of_unit( $unit->id );
		$placed   = array();
		foreach ( $rows as $row ) {
			$placed[ $row['item']->course_id ] = true;
		}
		$preset     = $editable ? Request::int( self::COURSE_ARG ) : 0;
		$preset     = isset( $placed[ $preset ] ) ? 0 : $preset;
		$choices    = $editable ? self::course_choices( array_keys( $placed ), $preset ) : array();
		$preset     = in_array( $preset, $choices, true ) ? $preset : 0;
		$course_ids = array_merge( array_keys( $placed ), $choices );
		$courses    = Services::course_repo()->get_many( $course_ids );
		$homes      = array();
		foreach ( array_keys( $placed ) as $course_id ) {
			if ( isset( $courses[ $course_id ] ) ) {
				$homes[] = $courses[ $course_id ]->home_post_id;
			}
		}
		if ( array() !== $homes ) {
			_prime_post_caches( $homes, false, false );
		}
		$titles = array();
		foreach ( Services::posts()->titles( ObjectType::COURSE, $course_ids, Switcher::current() ) as $id => $entry ) {
			$titles[ (int) $id ] = $entry;
		}
		$order = array_flip( array_keys( Fold::sort_titles( array_map( static fn( array $t ): string => $t['title'], $titles ) ) ) );
		usort(
			$rows,
			static fn( array $a, array $b ): int => array( $order[ $a['item']->course_id ] ?? PHP_INT_MAX, $a['item']->id ) <=> array( $order[ $b['item']->course_id ] ?? PHP_INT_MAX, $b['item']->id )
		);
		usort( $choices, static fn( int $a, int $b ): int => ( $order[ $a ] ?? PHP_INT_MAX ) <=> ( $order[ $b ] ?? PHP_INT_MAX ) );

		echo '<div class="rooster-lms rooster-lms-unit-courses" id="' . esc_attr( self::SECTION_ID ) . '" data-placements="' . esc_attr( (string) count( $rows ) ) . '">';
		if ( $heading ) {
			echo '<h3>' . esc_html__( 'Courses', 'rooster-lms' ) . '</h3>';
		}
		if ( null !== $unit && (int) $unit->home_post_id !== (int) $post->ID ) {
			self::render_translation_note( $unit, $is_quiz );
		}
		if ( $editable ) {
			wp_nonce_field( self::nonce_action( (int) $post->ID ), self::NONCE_FIELD, false );
		}
		$mode = null !== $unit && UnitType::QUIZ === $unit->type ? ( QuizMode::tryFrom( $unit->quiz_mode ) ?? QuizMode::GRADED ) : QuizMode::GRADED;
		if ( $preset > 0 ) {
			echo wp_kses( Notices::message_html( 'info', self::preset_message( $is_quiz, $titles[ $preset ]['title'] ?? '' ) ), Kses::admin() );
		}
		if ( array() !== $rows || 0 === $preset ) {
			self::render_list( $rows, $courses, $titles, $editable, $is_quiz, $mode );
		}
		if ( $editable ) {
			self::render_add( $choices, $titles, $preset );
			echo '<p class="description">' . esc_html( $is_quiz ? __( 'Course changes are saved when you save the quiz.', 'rooster-lms' ) : __( 'Course changes are saved when you save the lesson.', 'rooster-lms' ) ) . '</p>';
		}
		echo '</div>';
	}

	private static function render_translation_note( Unit $unit, bool $is_quiz ): void {
		$home = (int) $unit->home_post_id;
		$lang = self::language_name( Providers::current()->post_language( $home ) );
		$text = sprintf(
			/* translators: %s: name of the main language, for example English. */
			__( 'Edit the courses on the %s version', 'rooster-lms' ),
			$lang
		);
		$link  = $home > 0 && current_user_can( 'edit_post', $home ) ? (string) get_edit_post_link( $home, 'raw' ) : '';
		$intro = $is_quiz
			? __( 'Every language of this quiz shares one list of courses.', 'rooster-lms' )
			: __( 'Every language of this lesson shares one list of courses.', 'rooster-lms' );
		echo '<div class="notice notice-info inline rooster-lms-notice rooster-lms-courses-translation"><p>' . esc_html( $intro ) . ' ';
		if ( '' !== $link ) {
			echo '<a href="' . esc_url( $link . '#' . ( $is_quiz ? QuizMetaBox::ID : self::ID ) ) . '">' . esc_html( $text ) . '</a>.';
		} else {
			echo esc_html( $text ) . '.';
		}
		echo '</p></div>';
	}

	private static function language_name( string $code ): string {
		if ( '' === $code ) {
			return __( 'main language', 'rooster-lms' );
		}
		if ( class_exists( '\Locale' ) ) {
			$name = (string) \Locale::getDisplayLanguage( $code, (string) get_user_locale() );
			if ( '' !== $name && strtolower( $name ) !== strtolower( $code ) ) {
				return function_exists( 'mb_strtoupper' ) ? mb_strtoupper( mb_substr( $name, 0, 1 ) ) . mb_substr( $name, 1 ) : ucfirst( $name );
			}
		}
		return strtoupper( $code );
	}

	private static function render_list( array $rows, array $courses, array $titles, bool $editable, bool $is_quiz, QuizMode $mode ): void {
		if ( array() === $rows ) {
			$empty = $is_quiz
				? __( 'This quiz is not in any course yet. Learners can only take it once it is added to a course.', 'rooster-lms' )
				: __( 'This lesson is not in any course yet. Learners can only open it once it is added to a course.', 'rooster-lms' );
			echo wp_kses( Notices::message_html( 'warning', $empty ), Kses::admin() );
			return;
		}
		$count = count( $rows );
		echo '<p class="rooster-lms-used-in"><strong>' . esc_html(
			sprintf(
				/* translators: %s: number of courses. */
				_n( 'Used in %s course', 'Used in %s courses', $count, 'rooster-lms' ),
				number_format_i18n( $count )
			)
		) . '</strong></p>';
		$removable = array();
		foreach ( $rows as $row ) {
			$course                               = $courses[ $row['item']->course_id ] ?? null;
			$removable[ $row['item']->course_id ] = $editable && null !== $course && current_user_can( 'edit_post', $course->home_post_id );
		}
		$any_removable = in_array( true, $removable, true );
		$heads         = array( __( 'Course', 'rooster-lms' ), __( 'Section', 'rooster-lms' ), new Column( 'position', __( 'Position', 'rooster-lms' ), false, 'end' ), __( 'Required', 'rooster-lms' ), __( 'Opens', 'rooster-lms' ) );
		if ( $is_quiz ) {
			$heads[] = __( 'Completes when', 'rooster-lms' );
		}
		if ( $any_removable ) {
			$heads[] = new Column( 'remove', __( 'Remove from course', 'rooster-lms' ), false, 'center' );
		}
		$body = '';
		foreach ( $rows as $row ) {
			$item  = $row['item'];
			$title = $titles[ $item->course_id ] ?? array(
				'title'   => '',
				'post_id' => 0,
			);
			$label = esc_html( $title['title'] );
			$link  = self::course_edit_link( $title['post_id'], $courses[ $item->course_id ] ?? null );
			if ( '' !== $link ) {
				$label = '<a href="' . esc_url( $link ) . '">' . $label . '</a>';
			}
			if ( ObjectState::ACTIVE !== $row['course_state'] ) {
				$label .= ' <span class="rooster-lms-muted">' . esc_html( self::course_state_note( $row['course_state'] ) ) . '</span>';
			}
			$body .= '<tr data-item="' . esc_attr( (string) $item->id ) . '" data-course="' . esc_attr( (string) $item->course_id ) . '"><td>' . wp_kses( $label, Kses::admin() ) . '</td>';
			$body .= sprintf(
				'<td>%1$s</td><td>%2$s</td><td>%3$s</td><td>%4$s</td>',
				esc_html( null === $item->section_id ? __( 'No section', 'rooster-lms' ) : (string) $row['section_title'] ),
				esc_html( number_format_i18n( $item->position ) ),
				esc_html( $item->is_required ? __( 'Yes', 'rooster-lms' ) : __( 'No', 'rooster-lms' ) ),
				esc_html( CurriculumMetaBox::unlock_text( $item->rules ) )
			);
			if ( $is_quiz ) {
				$body .= '<td>' . esc_html( CurriculumMetaBox::completion_text( $item->rules->quiz_completion, $mode ) ) . '</td>';
			}
			if ( $any_removable ) {
				if ( $removable[ $item->course_id ] ) {
					$body .= sprintf(
						'<td><input type="checkbox" name="%1$s[remove][%2$d]" value="1" aria-label="%3$s" /></td>',
						esc_attr( self::FIELD ),
						(int) $item->id,
						esc_attr(
							sprintf(
								/* translators: %s: course title. */
								__( 'Remove from %s (progress is kept)', 'rooster-lms' ),
								$title['title']
							)
						)
					);
				} else {
					$body .= '<td><span aria-hidden="true">—</span></td>';
				}
			}
			$body .= '</tr>';
		}
		DataTable::display_bare( $heads, $body, 'rooster-lms-unit-placements', __( 'Courses that use it', 'rooster-lms' ) );
		if ( $any_removable ) {
			echo '<p class="description">' . esc_html__( 'Removing keeps the learners\' progress: adding it back to the course restores it.', 'rooster-lms' ) . '</p>';
		}
	}

	private static function course_edit_link( int $post_id, ?\RoosterLMS\Content\Course $course ): string {
		foreach ( array( $post_id, null === $course ? 0 : $course->home_post_id ) as $id ) {
			if ( $id > 0 && current_user_can( 'edit_post', $id ) ) {
				$link = (string) get_edit_post_link( $id, 'raw' );
				if ( '' !== $link ) {
					return $link . '#' . CurriculumMetaBox::ID;
				}
			}
		}
		return '';
	}

	private static function course_state_note( ObjectState $state ): string {
		return match ( $state ) {
			ObjectState::ARCHIVED => __( '(archived)', 'rooster-lms' ),
			default => __( '(not published)', 'rooster-lms' ),
		};
	}

	private static function render_add( array $choices, array $titles, int $preset = 0 ): void {
		echo '<h4 class="rooster-lms-unit-courses__add-title"><span class="rooster-lms-button rooster-lms-button--secondary rooster-lms-button--sm" aria-hidden="true">+</span> ' . esc_html__( 'Add to course…', 'rooster-lms' ) . '</h4>';
		if ( array() === $choices ) {
			echo '<p class="rooster-lms-muted">' . esc_html__( 'No other courses you can edit.', 'rooster-lms' ) . '</p>';
			return;
		}
		echo '<div class="rooster-lms-card rooster-lms-unit-courses__add"><div class="rooster-lms-card__body rooster-lms-form-row">';
		$sections = Services::curriculum_repo()->sections_of_courses( $choices );
		$chosen   = $preset > 0 ? self::preset_section( $sections[ $preset ] ?? array() ) : self::LAST_SECTION;
		echo '<p><label for="rooster-lms-add-course">' . esc_html__( 'Course', 'rooster-lms' ) . '</label> ';
		echo '<select id="rooster-lms-add-course" class="rooster-lms-select" name="' . esc_attr( self::FIELD ) . '[add_course]">';
		echo '<option value="0">' . esc_html__( '— Choose a course —', 'rooster-lms' ) . '</option>';
		foreach ( $choices as $course_id ) {
			echo '<option value="' . esc_attr( (string) $course_id ) . '"' . ( $course_id === $preset ? ' selected="selected"' : '' ) . '>' . esc_html( $titles[ $course_id ]['title'] ?? '' ) . '</option>';
		}
		echo '</select></p>';
		echo '<p><label for="rooster-lms-add-section">' . esc_html__( 'Section', 'rooster-lms' ) . '</label> ';
		echo '<select id="rooster-lms-add-section" class="rooster-lms-select" name="' . esc_attr( self::FIELD ) . '[add_section]" data-rooster-lms-sections-for="rooster-lms-add-course" aria-describedby="rooster-lms-add-position">';
		echo '<option value="' . esc_attr( self::LAST_SECTION ) . '"' . ( self::LAST_SECTION === $chosen ? ' selected="selected"' : '' ) . '>' . esc_html__( 'The course\'s last section', 'rooster-lms' ) . '</option>';
		echo '<option value="0"' . ( 0 === $chosen ? ' selected="selected"' : '' ) . '>' . esc_html__( 'No section', 'rooster-lms' ) . '</option>';
		foreach ( $choices as $course_id ) {
			if ( empty( $sections[ $course_id ] ) ) {
				continue;
			}
			echo '<optgroup label="' . esc_attr( $titles[ $course_id ]['title'] ?? '' ) . '" data-course="' . esc_attr( (string) $course_id ) . '">';
			foreach ( $sections[ $course_id ] as $section ) {
				echo '<option value="' . esc_attr( (string) $section->id ) . '"' . ( $section->id === $chosen ? ' selected="selected"' : '' ) . '>' . esc_html( $section->title ) . '</option>';
			}
			echo '</optgroup>';
		}
		echo '</select></p>';
		echo '</div></div>';
		echo '<p class="description" id="rooster-lms-add-position">' . esc_html__( 'Position: at the end of the section. Reorder the course\'s lessons and quizzes in the course editor.', 'rooster-lms' ) . '</p>';
	}

	private static function preset_section( array $sections ): int|string {
		$raw = Request::key( self::SECTION_ARG );
		if ( '' === $raw || ! ctype_digit( $raw ) ) {
			return self::LAST_SECTION;
		}
		$id = (int) $raw;
		if ( 0 === $id ) {
			return 0;
		}
		foreach ( $sections as $section ) {
			if ( $section->id === $id ) {
				return $id;
			}
		}
		return self::LAST_SECTION;
	}

	public static function preset_message( bool $is_quiz, string $course ): string {
		return $is_quiz
			/* translators: %s: course title. */
			? sprintf( __( 'Saving adds this quiz to «%s».', 'rooster-lms' ), $course )
			/* translators: %s: course title. */
			: sprintf( __( 'Saving adds this lesson to «%s».', 'rooster-lms' ), $course );
	}

	private static function course_choices( array $placed, int $extra = 0 ): array {
		$args = array(
			'post_type'              => PostTypes::COURSE,
			'post_status'            => array( 'publish', 'draft', 'pending', 'future', 'private' ),
			'posts_per_page'         => self::COURSE_LIMIT,
			'orderby'                => array(
				'date' => 'DESC',
				'ID'   => 'DESC',
			),
			'fields'                 => 'ids',
			'no_found_rows'          => true,
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
			'suppress_filters'       => false,
		);
		if ( ! current_user_can( 'edit_others_rooster_courses' ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- a Rooster post-type capability (Core\Capabilities::post_type_capabilities()).
			$args['author'] = get_current_user_id();
		}
		$post_ids = array_map( 'intval', get_posts( $args ) );
		if ( array() === $post_ids && $extra <= 0 ) {
			return array();
		}
		$ids = array() === $post_ids ? array() : array_values( Services::course_repo()->ids_for_posts( $post_ids ) );
		if ( $extra > 0 ) {
			$ids[] = $extra;
		}
		$ids     = array_values( array_diff( array_unique( $ids ), $placed ) );
		$courses = Services::course_repo()->get_many( $ids );
		$homes   = array();
		foreach ( $courses as $course ) {
			if ( ObjectState::TRASHED !== $course->state ) {
				$homes[] = $course->home_post_id;
			}
		}
		if ( array() !== $homes ) {
			_prime_post_caches( $homes, false, false );
		}
		$out = array();
		foreach ( $courses as $course ) {
			if ( ObjectState::TRASHED !== $course->state && current_user_can( 'edit_post', $course->home_post_id ) ) {
				$out[] = $course->id;
			}
		}
		return $out;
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
		$post                   = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || ! in_array( $post->post_type, array( PostTypes::LESSON, PostTypes::QUIZ ), true )
			|| ( array() === $in['remove'] && $in['course'] <= 0 ) ) {
			return;
		}
		$unit = self::unit( $post_id );
		if ( null === $unit && $in['course'] > 0 ) {
			$unit_id = Services::courses()->ensure_unit_for_post( $post_id );
			$unit    = $unit_id > 0 ? ( Services::unit_repo()->get_many( array( $unit_id ) )[ $unit_id ] ?? null ) : null;
		}
		if ( null === $unit ) {
			return;
		}
		if ( ! self::editable( $post, $unit ) ) {
			$this->notices[ $post_id ] = ErrorCode::FORBIDDEN->value;
			return;
		}
		$items = array();
		foreach ( Services::curriculum_repo()->placements_of_unit( $unit->id ) as $row ) {
			$items[ $row['item']->id ] = $row['item'];
		}
		$remove = array_values( array_intersect( $in['remove'], array_keys( $items ) ) );
		$touch  = array_map( static fn( int $id ): int => $items[ $id ]->course_id, $remove );
		if ( $in['course'] > 0 ) {
			$touch[] = $in['course'];
		}
		$courses = Services::course_repo()->get_many( $touch );
		foreach ( $touch as $course_id ) {
			$course = $courses[ $course_id ] ?? null;
			if ( null === $course || ObjectState::TRASHED === $course->state || ! current_user_can( 'edit_post', $course->home_post_id ) ) {
				$this->notices[ $post_id ] = ErrorCode::FORBIDDEN->value;
				return;
			}
		}
		$section = $in['section'];
		if ( $in['course'] > 0 && self::LAST_SECTION === $section ) {
			$sections = Services::curriculum_repo()->outline( $in['course'] )->sections;
			$section  = array() === $sections ? 0 : end( $sections )->id;
		}
		$actor = Actor::admin( get_current_user_id() );
		try {
			Transaction::run(
				function () use ( $remove, $in, $unit, $section, $actor ): void {
					$curriculum = Services::curriculum();
					foreach ( $remove as $item_id ) {
						$curriculum->remove_item( $item_id, $actor );
					}
					if ( $in['course'] > 0 ) {
						$curriculum->add_units( $in['course'], array( $unit->id ), (int) $section > 0 ? (int) $section : null, $actor );
					}
				}
			);
		} catch ( DomainError $e ) {
			$this->notices[ $post_id ] = AdminPost::error_key( $e );
		} catch ( DbError $e ) {
			$this->notices[ $post_id ] = ErrorCode::DB->value;
		}
	}

	private function input( int $post_id ): ?array {
		if ( ! Request::posted_nonce_valid( self::NONCE_FIELD, self::nonce_action( $post_id ) ) ) {
			return null;
		}
		$raw     = Request::posted_array( self::FIELD );
		$section = is_scalar( $raw['add_section'] ?? null ) ? sanitize_key( (string) $raw['add_section'] ) : '';
		$remove  = array();
		foreach ( is_array( $raw['remove'] ?? null ) ? $raw['remove'] : array() as $id => $flag ) {
			if ( absint( $id ) > 0 && ! empty( $flag ) ) {
				$remove[] = absint( $id );
			}
		}
		return array(
			'course'  => is_scalar( $raw['add_course'] ?? null ) ? absint( $raw['add_course'] ) : 0,
			'section' => ctype_digit( $section ) ? (int) $section : self::LAST_SECTION,
			'remove'  => array_values( array_unique( $remove ) ),
		);
	}

	public function enqueue_editor(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$post   = get_post();
		if ( null === $screen || 'post' !== $screen->base || ! $post instanceof \WP_Post || $post->post_type !== $screen->post_type
			|| ! in_array( $post->post_type, array( PostTypes::LESSON, PostTypes::QUIZ ), true ) ) {
			return;
		}
		$unit = self::unit( (int) $post->ID );
		if ( ! self::editable( $post, $unit ) || ( null !== $unit && array() !== Services::curriculum_repo()->placements_of_unit( $unit->id ) ) ) {
			return;
		}
		$is_quiz = PostTypes::QUIZ === $post->post_type;
		Connections\ConnectionsModule::register_anchor_script();
		wp_enqueue_script(
			self::SCRIPT,
			plugins_url( 'assets/admin/unit-courses.js', ROOSTER_LMS_FILE ),
			array( 'wp-data', 'wp-notices', 'wp-dom-ready', Connections\ConnectionsModule::ANCHOR_SCRIPT ),
			ROOSTER_LMS_VERSION,
			array( 'in_footer' => true )
		);
		wp_add_inline_script(
			self::SCRIPT,
			'window.roosterLmsUnitCourses = ' . wp_json_encode( self::editor_settings( $is_quiz, self::preset_title() ) ) . ';',
			'before'
		);
	}

	private static function preset_title(): string {
		$id     = Request::int( self::COURSE_ARG );
		$course = $id > 0 ? Services::course_repo()->get( $id ) : null;
		if ( null === $course || ObjectState::TRASHED === $course->state || ! current_user_can( 'edit_post', $course->home_post_id ) ) {
			return '';
		}
		return Services::posts()->titles( ObjectType::COURSE, array( $id ), Switcher::current() )[ $id ]['title'] ?? '';
	}

	public static function editor_settings( bool $is_quiz, string $course = '' ): array {
		if ( '' !== $course ) {
			$message = $is_quiz
				/* translators: %s: course title. */
				? sprintf( __( 'This quiz is not in any course yet — saving adds it to «%s».', 'rooster-lms' ), $course )
				/* translators: %s: course title. */
				: sprintf( __( 'This lesson is not in any course yet — saving adds it to «%s».', 'rooster-lms' ), $course );
		} else {
			$message = $is_quiz
				? __( 'This quiz is not in any course yet — add it in the Courses box below.', 'rooster-lms' )
				: __( 'This lesson is not in any course yet — add it in the Courses box below.', 'rooster-lms' );
		}
		return array(
			'message' => $message,
			'action'  => __( 'Open the Courses box', 'rooster-lms' ),
			'box'     => $is_quiz ? QuizMetaBox::ID : self::ID,
			'target'  => self::SECTION_ID,
			'focus'   => 'rooster-lms-add-course',
		);
	}
}

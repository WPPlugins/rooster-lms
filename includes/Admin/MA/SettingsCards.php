<?php

namespace RoosterLMS\Admin\MA;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\SettingsPage;
use RoosterLMS\Community\CommunitySettings;
use RoosterLMS\Core\Settings;
use RoosterLMS\Learn\LessonButtons;
use RoosterLMS\Media\MediaSettings;
use RoosterLMS\Media\MediaSource;

defined( 'ABSPATH' ) || exit;

final class SettingsCards {

	public const MEDIA = 'rooster_lms_media';

	public const COMMUNITY = 'rooster_lms_community';

	public const LESSON_BUTTONS = 'rooster_lms_lesson_buttons';

	public function admin_init(): void {
		register_setting(
			SettingsPage::GROUP,
			MediaSettings::OPTION,
			array(
				'type'              => 'object',
				'sanitize_callback' => array( self::class, 'sanitize_media' ),
				'show_in_rest'      => false,
			)
		);
		register_setting(
			SettingsPage::GROUP,
			CommunitySettings::OPTION,
			array(
				'type'              => 'object',
				'sanitize_callback' => array( self::class, 'sanitize_community' ),
				'show_in_rest'      => false,
			)
		);
		register_setting(
			SettingsPage::GROUP,
			LessonButtons::OPTION,
			array(
				'type'              => 'object',
				'sanitize_callback' => array( self::class, 'sanitize_lesson_buttons' ),
				'show_in_rest'      => false,
			)
		);
		$page = AdminModule::SETTINGS_SLUG;
		add_settings_section( self::MEDIA, __( 'Media', 'rooster-lms' ), '__return_false', $page );
		add_settings_field( 'rooster_lms_media_sources', __( 'Media sources', 'rooster-lms' ), array( $this, 'sources_field' ), $page, self::MEDIA, array( 'key' => 'sources', 'help' => array( self::class, 'help' ) ) );
		add_settings_field( 'rooster_lms_media_strict', __( 'Strict mode', 'rooster-lms' ), array( $this, 'media_flag' ), $page, self::MEDIA, array( 'key' => 'strict', 'label_for' => 'rooster-lms-media-strict' ) );
		add_settings_field( 'rooster_lms_media_block_manual', __( 'Completion', 'rooster-lms' ), array( $this, 'media_flag' ), $page, self::MEDIA, array( 'key' => 'block_manual', 'label_for' => 'rooster-lms-media-block_manual' ) );

		add_settings_section( self::LESSON_BUTTONS, __( 'Lesson buttons', 'rooster-lms' ), '__return_false', $page );
		add_settings_field( 'rooster_lms_lesson_complete', __( '"Mark as complete"', 'rooster-lms' ), array( $this, 'lesson_flag' ), $page, self::LESSON_BUTTONS, array( 'key' => 'complete', 'label_for' => 'rooster-lms-lesson-complete' ) );
		add_settings_field( 'rooster_lms_lesson_nav', __( 'Previous and Next', 'rooster-lms' ), array( $this, 'lesson_flag' ), $page, self::LESSON_BUTTONS, array( 'key' => 'nav', 'label_for' => 'rooster-lms-lesson-nav' ) );
		add_settings_field( 'rooster_lms_lesson_next_completes', __( 'Next', 'rooster-lms' ), array( $this, 'lesson_flag' ), $page, self::LESSON_BUTTONS, array( 'key' => 'next_completes', 'label_for' => 'rooster-lms-lesson-next-completes', 'help' => array( self::class, 'help' ) ) );

		add_settings_section( self::COMMUNITY, __( 'Course community', 'rooster-lms' ), '__return_false', $page );
		add_settings_field( 'rooster_lms_qa_enabled', __( 'Questions and answers', 'rooster-lms' ), array( $this, 'community_flag' ), $page, self::COMMUNITY, array( 'key' => 'qa_enabled', 'label_for' => 'rooster-lms-community-qa_enabled' ) );
		add_settings_field( 'rooster_lms_qa_mode', __( 'Q&A moderation', 'rooster-lms' ), array( $this, 'community_select' ), $page, self::COMMUNITY, array( 'key' => 'qa_mode', 'label_for' => 'rooster-lms-community-qa_mode', 'help' => array( self::class, 'help' ) ) );
		add_settings_field( 'rooster_lms_qa_private', __( 'Private questions', 'rooster-lms' ), array( $this, 'community_flag' ), $page, self::COMMUNITY, array( 'key' => 'qa_private', 'label_for' => 'rooster-lms-community-qa_private' ) );
		add_settings_field( 'rooster_lms_qa_place', __( 'Q&A place', 'rooster-lms' ), array( $this, 'community_select' ), $page, self::COMMUNITY, array( 'key' => 'qa_place', 'label_for' => 'rooster-lms-community-qa_place', 'help' => array( self::class, 'help' ) ) );
		add_settings_field( 'rooster_lms_qa_rate_limit', __( 'Posts an hour', 'rooster-lms' ), array( $this, 'community_number' ), $page, self::COMMUNITY, array( 'key' => 'qa_rate_limit', 'label_for' => 'rooster-lms-community-qa_rate_limit' ) );
		add_settings_field( 'rooster_lms_reviews_enabled', __( 'Reviews', 'rooster-lms' ), array( $this, 'community_flag' ), $page, self::COMMUNITY, array( 'key' => 'reviews_enabled', 'label_for' => 'rooster-lms-community-reviews_enabled' ) );
		add_settings_field( 'rooster_lms_reviews_eligibility', __( 'Who may review', 'rooster-lms' ), array( $this, 'community_select' ), $page, self::COMMUNITY, array( 'key' => 'reviews_eligibility', 'label_for' => 'rooster-lms-community-reviews_eligibility' ) );
		add_settings_field( 'rooster_lms_reviews_min_percent', __( 'Progress needed', 'rooster-lms' ), array( $this, 'community_number' ), $page, self::COMMUNITY, array( 'key' => 'reviews_min_percent', 'label_for' => 'rooster-lms-community-reviews_min_percent', 'help' => array( self::class, 'help' ) ) );
		add_settings_field( 'rooster_lms_reviews_approval', __( 'Approval', 'rooster-lms' ), array( $this, 'community_flag' ), $page, self::COMMUNITY, array( 'key' => 'reviews_approval', 'label_for' => 'rooster-lms-community-reviews_approval' ) );
		add_settings_field( 'rooster_lms_waitlist_guests', __( 'Waitlists', 'rooster-lms' ), array( $this, 'community_flag' ), $page, self::COMMUNITY, array( 'key' => 'waitlist_guests', 'label_for' => 'rooster-lms-community-waitlist_guests' ) );
		add_settings_field( 'rooster_lms_course_jsonld', __( 'Structured data', 'rooster-lms' ), array( $this, 'jsonld_field' ), $page, self::COMMUNITY, array( 'key' => 'course_jsonld', 'help' => array( self::class, 'help' ) ) );
		self::place( $page );
	}

	public static function help( array $args ): array {
		$help = match ( $args['key'] ?? '' ) {
			'sources' => __( 'The sources staff may choose for new lesson and intro media. Media added before keeps its source.', 'rooster-lms' ),
			'next_completes' => __( 'Each organisation may choose otherwise for its learners, on its Settings tab. A quiz is never completed by Next: it completes through its attempts.', 'rooster-lms' ),
			'qa_mode' => __( 'The default of every course; a course can choose its own. Staff posts never wait.', 'rooster-lms' ),
			'qa_place' => __( 'A lesson that places the Q&A block itself keeps it where it is.', 'rooster-lms' ),
			'reviews_min_percent' => __( 'Used while "Who may review" is "Learners past the progress below".', 'rooster-lms' ),
			'course_jsonld' => __( 'Add FAQPage / AggregateRating structured data to public course pages, so search engines can show the questions and the stars. Off by default.', 'rooster-lms' ),
			default => '',
		};
		return '' !== $help ? array( 'help' => $help ) : array();
	}

	private static function place( string $page ): void {
		global $wp_settings_sections;
		$sections = (array) ( $wp_settings_sections[ $page ] ?? array() );
		$ours     = array();
		foreach ( array( self::MEDIA, self::LESSON_BUTTONS, self::COMMUNITY ) as $id ) {
			if ( isset( $sections[ $id ] ) ) {
				$ours[ $id ] = $sections[ $id ];
				unset( $sections[ $id ] );
			}
		}
		$out = array();
		foreach ( $sections as $id => $section ) {
			$out[ $id ] = $section;
			if ( 'rooster_lms_files' === $id ) {
				$out += $ours;
				$ours = array();
			}
		}
		$wp_settings_sections[ $page ] = $out + $ours; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the order of our own sections.
	}

	public static function sanitize_media( $value ): array {
		if ( ! is_array( $value ) ) {
			return MediaSettings::all();
		}
		$value['sources'] = array_values( array_filter( (array) ( $value['sources'] ?? array() ), static fn( $s ): bool => is_string( $s ) && '' !== $s ) );
		MediaSettings::forget();
		return MediaSettings::sanitize( $value );
	}

	public static function sanitize_community( $value ): array {
		return is_array( $value ) ? CommunitySettings::sanitize( array_merge( CommunitySettings::all(), $value ) ) : CommunitySettings::all();
	}

	public static function sanitize_lesson_buttons( $value ): array {
		LessonButtons::forget();
		return is_array( $value ) ? LessonButtons::sanitize( array_merge( LessonButtons::site(), $value ) ) : LessonButtons::site();
	}

	public static function source_labels(): array {
		return array(
			MediaSource::FILE->slug()      => __( 'Files of the media library', 'rooster-lms' ),
			MediaSource::YOUTUBE->slug()   => __( 'YouTube', 'rooster-lms' ),
			MediaSource::VIMEO->slug()     => __( 'Vimeo', 'rooster-lms' ),
			MediaSource::EXTERNAL->slug()  => __( 'A file at another address', 'rooster-lms' ),
			MediaSource::EMBED->slug()     => __( 'Embed code', 'rooster-lms' ),
			MediaSource::SHORTCODE->slug() => __( 'Shortcode', 'rooster-lms' ),
			MediaSource::PRESTO->slug()    => __( 'Presto Player (with Rooster LMS Pro)', 'rooster-lms' ),
			MediaSource::VDOCIPHER->slug() => __( 'VdoCipher (with Rooster LMS Pro)', 'rooster-lms' ),
		);
	}

	public function sources_field(): void {
		$on   = MediaSettings::all()['sources'];
		$name = MediaSettings::OPTION . '[sources][]';
		echo '<fieldset><legend class="screen-reader-text">' . esc_html__( 'Media sources', 'rooster-lms' ) . '</legend><input type="hidden" name="' . esc_attr( $name ) . '" value="" />';
		foreach ( self::source_labels() as $slug => $label ) {
			printf(
				'<label class="rooster-lms-ma-check"><input type="checkbox" name="%1$s" value="%2$s"%3$s /> %4$s</label><br />',
				esc_attr( $name ),
				esc_attr( $slug ),
				checked( in_array( $slug, $on, true ), true, false ),
				esc_html( $label )
			);
		}
		echo '</fieldset>';
	}

	public function media_flag( $args ): void {
		$key    = is_array( $args ) ? (string) ( $args['key'] ?? '' ) : '';
		$labels = array(
			'strict'       => __( 'Learners cannot skip ahead: only the seconds actually played count towards the part watched', 'rooster-lms' ),
			'block_manual' => __( 'A lesson whose media needs a part watched completes only when that part is watched, not by "Mark as complete"', 'rooster-lms' ),
		);
		if ( ! isset( $labels[ $key ] ) ) {
			return;
		}
		self::toggle( MediaSettings::OPTION, $key, 'rooster-lms-media-' . $key, true === MediaSettings::all()[ $key ], $labels[ $key ] );
	}

	public function lesson_flag( $args ): void {
		$key    = is_array( $args ) ? (string) ( $args['key'] ?? '' ) : '';
		$labels = array(
			'complete'       => __( 'Learners see a "Mark as complete" button under a lesson. It marks the lesson complete; the learner stays on the page', 'rooster-lms' ),
			'nav'            => __( 'Learners see Previous and Next buttons under a lesson or quiz. Next leads to the next lesson the learner may open, and after the last one to the next course', 'rooster-lms' ),
			'next_completes' => __( 'Next marks the lesson complete before it opens the next one', 'rooster-lms' ),
		);
		if ( ! isset( $labels[ $key ] ) ) {
			return;
		}
		self::toggle( LessonButtons::OPTION, $key, 'rooster-lms-lesson-' . str_replace( '_', '-', $key ), true === LessonButtons::site()[ $key ], $labels[ $key ] );
	}

	public function community_flag( $args ): void {
		$key    = is_array( $args ) ? (string) ( $args['key'] ?? '' ) : '';
		$labels = array(
			'qa_enabled'       => __( 'Learners and course staff ask and answer questions under each lesson', 'rooster-lms' ),
			'qa_private'       => __( 'Learners may ask a question that only the course staff see; a course can switch this off', 'rooster-lms' ),
			'reviews_enabled'  => __( 'Learners review courses with stars and a text; a course can switch this off', 'rooster-lms' ),
			'reviews_approval' => __( 'New and edited reviews wait for approval before they are public', 'rooster-lms' ),
			'waitlist_guests'  => __( 'Visitors without an account may join a coming-soon waitlist with a confirmed e-mail address', 'rooster-lms' ),
		);
		if ( ! isset( $labels[ $key ] ) ) {
			return;
		}
		self::toggle( CommunitySettings::OPTION, $key, 'rooster-lms-community-' . $key, true === CommunitySettings::get( $key ), $labels[ $key ] );
	}

	public function jsonld_field(): void {
		echo '<fieldset><legend class="screen-reader-text">' . esc_html__( 'Structured data', 'rooster-lms' ) . '</legend>';
		self::toggle( Settings::OPTION, 'course_jsonld_faq', 'rooster-lms-course_jsonld_faq', true === Settings::get( 'course_jsonld_faq' ), __( 'Add FAQPage structured data (the course\'s FAQs) to public course pages', 'rooster-lms' ) );
		echo '<br />';
		self::toggle( Settings::OPTION, 'course_jsonld_rating', 'rooster-lms-course_jsonld_rating', true === Settings::get( 'course_jsonld_rating' ), __( 'Add AggregateRating structured data (the approved reviews) to public course pages', 'rooster-lms' ) );
		echo '</fieldset>';
	}

	public function community_select( $args ): void {
		$key     = is_array( $args ) ? (string) ( $args['key'] ?? '' ) : '';
		$options = match ( $key ) {
			'qa_mode' => array(
				'2' => __( 'Posts appear at once', 'rooster-lms' ),
				'3' => __( 'A learner\'s first post waits for approval', 'rooster-lms' ),
				'4' => __( 'Every post waits for approval', 'rooster-lms' ),
				'5' => __( 'Instructor-led: the course staff start the questions, learners reply', 'rooster-lms' ),
				'1' => __( 'Closed: no new questions', 'rooster-lms' ),
			),
			'qa_place'            => array(
				'panel'  => __( 'In a side panel, opened by a tab in the middle of the page\'s edge (in the corner on phones and tablets)', 'rooster-lms' ),
				'corner' => __( 'In a side panel, opened by a button in the corner of the lesson page', 'rooster-lms' ),
				'end'    => __( 'At the end of the lesson, after its quiz', 'rooster-lms' ),
			),
			'reviews_eligibility' => array(
				'enrolled'  => __( 'Every enrolled learner', 'rooster-lms' ),
				'progress'  => __( 'Learners past the progress below', 'rooster-lms' ),
				'completed' => __( 'Learners who completed the course', 'rooster-lms' ),
			),
			default => array(),
		};
		if ( array() === $options ) {
			return;
		}
		$value = (string) CommunitySettings::get( $key );
		printf( '<select id="%1$s" name="%2$s" class="%3$s">', esc_attr( 'rooster-lms-community-' . $key ), esc_attr( CommunitySettings::OPTION . '[' . $key . ']' ), esc_attr( \RoosterLMS\UI\Ui::select_class() ) );
		foreach ( $options as $option => $label ) {
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( (string) $option ), selected( (string) $option, $value, false ), esc_html( $label ) );
		}
		echo '</select>';
	}

	public function community_number( $args ): void {
		$key = is_array( $args ) ? (string) ( $args['key'] ?? '' ) : '';
		if ( ! in_array( $key, array( 'qa_rate_limit', 'reviews_min_percent' ), true ) ) {
			return;
		}
		$max = 'qa_rate_limit' === $key ? 1000 : 100;
		printf(
			'<input type="number" class="' . esc_attr( \RoosterLMS\UI\Ui::input_class( 'small-text', array( 'short' => true ) ) ) . '" id="%1$s" name="%2$s" value="%3$s" min="%4$d" max="%5$d" step="1" /> %6$s',
			esc_attr( 'rooster-lms-community-' . $key ),
			esc_attr( CommunitySettings::OPTION . '[' . $key . ']' ),
			esc_attr( (string) (int) CommunitySettings::get( $key ) ),
			'qa_rate_limit' === $key ? 0 : 1,
			(int) $max,
			esc_html( 'qa_rate_limit' === $key ? __( 'posts and reviews a learner may write an hour (0 = no limit)', 'rooster-lms' ) : __( 'percent of the course done', 'rooster-lms' ) )
		);
	}

	private static function toggle( string $option, string $key, string $id, bool $on, string $label ): void {
		$kit = \RoosterLMS\UI\Ui::kit_toggle( $option . '[' . $key . ']', $on, array( 'id' => $id, 'label' => $label ) );
		if ( null !== $kit ) {
			\RoosterLMS\UI\Kses::out( $kit, \RoosterLMS\UI\Kses::admin() );
		} else {
			printf(
				'<input type="hidden" name="%1$s" value="0" /><label class="rooster-lms-toggle"><input class="rooster-lms-toggle__input" type="checkbox" role="switch" id="%2$s" name="%1$s" value="1"%3$s /> <span class="rooster-lms-toggle__label">%4$s</span></label>',
				esc_attr( $option . '[' . $key . ']' ),
				esc_attr( $id ),
				checked( $on, true, false ),
				esc_html( $label )
			);
		}
	}
}

<?php

namespace RoosterLMS\Admin;

use RoosterLMS\Assessment\Delivery;
use RoosterLMS\Assessment\Disclosure;
use RoosterLMS\Assessment\PolicyRepository;
use RoosterLMS\Assessment\PolicyValues;
use RoosterLMS\Assessment\QuestionType;
use RoosterLMS\Assessment\QuizMode;
use RoosterLMS\Assessment\SealedProgress;
use RoosterLMS\Assessment\QuizVersions;
use RoosterLMS\Assessment\QuizService;
use RoosterLMS\Assessment\QuizSettings;
use RoosterLMS\Assessment\ReviewMode;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Content\Unit;
use RoosterLMS\Content\UnitType;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\DbError;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Feedback\FeedbackForm;
use RoosterLMS\Feedback\FeedbackScope;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Kses;

defined( 'ABSPATH' ) || exit;

final class QuizMetaBox {

	public const ID = 'rooster-lms-quiz';

	public const NONCE_FIELD = 'rooster_lms_quiz_nonce';

	public const KEEP_COURSE = 'rooster_lms_feedback_course';
	public const KEEP_RETURN = 'rooster_lms_feedback_return';

	public const FIELD = 'rooster_lms_quiz';

	public const MAX_MINUTES = 1440;

	private const REASONS = array(
		'pass_percent'                => 'quiz_settings_invalid',
		'max_attempts'                => 'quiz_settings_invalid',
		'time_limit'                  => 'quiz_settings_invalid',
		'keys_missing'                => 'quiz_keys_missing',
		'bad_value'                   => 'policy_bad_value',
		'window_order'                => 'policy_window_order',
		'disclosure_needs_sequential' => 'policy_needs_sequential',
		'not_level_field'             => 'policy_bad_value',
	);

	private array $notices = array();

	private array $counts = array();

	private array $done = array();

	public static function nonce_action( int $post_id ): string {
		return 'rooster_lms_quiz_' . $post_id;
	}

	public function add(): void {
		add_meta_box( self::ID, __( 'Courses, quiz settings and questions', 'rooster-lms' ), array( $this, 'render' ), PostTypes::QUIZ, 'normal', 'high' );
	}

	public function notice( int $post_id ): string {
		return $this->notices[ $post_id ] ?? '';
	}

	public function redirect_location( $location, $post_id = 0 ): string {
		$location = is_string( $location ) ? $location : '';
		if ( '' !== $location && PostTypes::QUIZ === get_post_type( (int) $post_id ) && Request::posted_nonce_valid( self::NONCE_FIELD, self::nonce_action( (int) $post_id ) ) ) {
			$keep = array_filter(
				array(
					'course'                      => Request::posted_int( self::KEEP_COURSE ),
					FeedbackFormsPage::RETURN_ARG => Request::posted_int( self::KEEP_RETURN ),
				)
			);
			if ( array() !== $keep ) {
				$location = add_query_arg( $keep, $location );
			}
		}
		$key = $this->notice( (int) $post_id );
		return '' === $key || '' === $location ? $location : Notices::url( $location, $key, $this->counts[ (int) $post_id ] ?? array() );
	}

	private static function unit( int $post_id ): ?Unit {
		$unit_id = Services::unit_repo()->id_for_post( $post_id );
		$unit    = $unit_id > 0 ? ( Services::unit_repo()->get_many( array( $unit_id ) )[ $unit_id ] ?? null ) : null;
		return null !== $unit && UnitType::QUIZ === $unit->type ? $unit : null;
	}

	public function render( $post ): void {
		if ( ! $post instanceof \WP_Post ) {
			return;
		}
		UnitCoursesBox::section( $post, true );
		$unit = self::unit( (int) $post->ID );
		if ( null === $unit ) {
			echo '<p>' . esc_html__( 'Save the quiz to edit its settings.', 'rooster-lms' ) . '</p>';
			return;
		}
		self::render_feedback( $post, $unit );
		$home     = (int) $unit->home_post_id;
		$editable = $home > 0 && current_user_can( 'edit_post', $home );
		echo '<div class="rooster-lms-quiz-box">';
		if ( (int) $post->ID !== $home ) {
			echo wp_kses( Notices::message_html( 'info', __( 'Every language of this quiz shares these settings and its answer keys: change the answers in the main language\'s post. Here you translate the texts only.', 'rooster-lms' ) ), Kses::admin() );
		}
		if ( ! $editable ) {
			echo wp_kses( Notices::message_html( 'warning', __( 'You can view but not change the quiz settings: they belong to every language of the quiz, and you cannot edit the quiz\'s main post.', 'rooster-lms' ) ), Kses::admin() );
		} else {
			wp_nonce_field( self::nonce_action( (int) $post->ID ), self::NONCE_FIELD, false );
		}
		$settings = Services::quizzes()->settings( $unit->id );
		$this->render_settings( $settings, $editable );
		$this->render_delivery( $settings, $unit, $editable );
		$this->render_questions( $unit );
		$this->render_attempts( $unit, $editable );
		if ( $editable ) {
			echo '<p class="description">' . esc_html__( 'Changes are saved when you save the quiz.', 'rooster-lms' ) . '</p>';
		}
		echo '</div>';
	}

	public static function render_feedback( \WP_Post $post, Unit $unit ): void {
		echo '<div class="rooster-lms rooster-lms-quiz-feedback" id="rooster-lms-quiz-feedback">';
		echo '<h3>' . esc_html__( 'Feedback form', 'rooster-lms' ) . '</h3>';
		if ( QuizMode::SURVEY->value !== $unit->quiz_mode ) {
			echo '<p class="description" data-feedback="not-survey">' . esc_html__( 'Set the mode to Survey to use this quiz as a feedback form.', 'rooster-lms' ) . '</p></div>';
			return;
		}
		$forms   = Services::feedback_repo()->for_unit( $unit->id );
		$manage  = current_user_can( FeedbackFormsPage::CAP ); // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- AdminModule::SETTINGS_CAP.
		$preset  = Request::int( 'course' );
		$lang    = Switcher::current();
		$ids     = array_values( array_filter( array_map( static fn( FeedbackForm $f ): int => $f->course_id, $forms ) ) );
		$courses = Services::posts()->titles( ObjectType::COURSE, $preset > 0 ? array_merge( $ids, array( $preset ) ) : $ids, $lang );
		$see_orgs = $manage || current_user_can( AdminModule::ORGS_CAP ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster site capability (Core\Capabilities::SITE).
		$orgs     = $see_orgs ? Services::org_repo()->names( array_values( array_filter( array_map( static fn( FeedbackForm $f ): int => $f->org_id, $forms ) ) ), $lang ) : array();
		$counts   = FeedbackFormsPage::response_counts( array_map( static fn( FeedbackForm $f ): int => $f->id, $forms ) );
		$name     = '' !== trim( $post->post_title ) ? $post->post_title : __( '(no title)', 'rooster-lms' );
		echo '<p class="rooster-lms-feedback-used" data-forms="' . esc_attr( (string) count( $forms ) ) . '">' . esc_html(
			array() === $forms
				? __( 'This questionnaire is not attached to any course yet: learners are not asked it.', 'rooster-lms' )
				: sprintf(
					/* translators: %s: number of feedback form attachments. */
					_n( 'Attached %s time:', 'Attached %s times:', count( $forms ), 'rooster-lms' ),
					number_format_i18n( count( $forms ) )
				)
		) . '</p>';
		if ( array() !== $forms ) {
			$body = '';
			foreach ( $forms as $f ) {
				$where = FeedbackScope::where( $f->scope );
				$cell  = esc_html( $where );
				if ( $manage ) {
					$cell .= RowActions::html(
						array(
							RowActions::edit(
								AdminModule::page_url(
									AdminModule::FEEDBACK_FORMS_SLUG,
									array(
										'form' => $f->id,
										FeedbackFormsPage::RETURN_ARG => (int) $post->ID,
									)
								) . '#' . FeedbackFormsPage::FORM_ID
							),
							$f->is_active() ? RowActions::archive( 'rooster_lms_feedback_form_archive', $f->id ) : RowActions::restore( 'rooster_lms_feedback_form_restore', $f->id ),
							RowActions::delete( 'rooster_lms_feedback_form_delete', $f->id, $name ),
						)
					);
				}
				$body .= sprintf(
					'<tr data-form="%1$d" data-state="%2$s"><td>%3$s</td><td>%4$s</td><td>%5$s</td><td>%6$s</td><td>%7$s</td><td>%8$s</td></tr>',
					(int) $f->id,
					$f->is_active() ? 'active' : 'archived',
					$cell,
					esc_html( 0 === $f->org_id ? __( 'Every organisation', 'rooster-lms' ) : ( $see_orgs ? ( $orgs[ $f->org_id ] ?? '#' . $f->org_id ) : __( 'One organisation', 'rooster-lms' ) ) ),
					0 === $f->course_id ? esc_html__( 'Every course', 'rooster-lms' ) : self::course_link( $courses[ $f->course_id ] ?? null, $f->course_id ),
					esc_html( $f->privacy->label() ),
					esc_html( number_format_i18n( $counts[ $f->id ] ?? 0 ) ),
					$f->is_active() ? esc_html__( 'Active', 'rooster-lms' ) : esc_html__( 'Archived', 'rooster-lms' )
				);
			}
			DataTable::display_bare(
				array(
					__( 'Asked at', 'rooster-lms' ),
					__( 'Organisation', 'rooster-lms' ),
					__( 'Course', 'rooster-lms' ),
					__( 'Privacy', 'rooster-lms' ),
					new Column( 'responses', __( 'Responses', 'rooster-lms' ), false, 'end' ),
					__( 'Status', 'rooster-lms' ),
				),
				$body,
				'rooster-lms-quiz-feedback-forms',
				__( 'Where this questionnaire is asked', 'rooster-lms' )
			);
		}
		if ( $manage ) {
			$title = $preset > 0 && isset( $courses[ $preset ] ) ? (string) $courses[ $preset ]['title'] : '';
			$label = '' !== $title
				/* translators: %s: course title. */
				? sprintf( __( 'Attach to “%s”', 'rooster-lms' ), $title )
				: __( 'Attach to a course…', 'rooster-lms' );
			$back = Request::int( FeedbackFormsPage::RETURN_ARG );
			$back = $back > 0 && $back !== (int) $post->ID && '' !== FeedbackFormsPage::return_url( $back ) ? $back : 0;
			$url  = FeedbackFormsPage::attach_url(
				array(
					'unit'                        => $unit->id,
					'course'                      => '' !== $title ? $preset : 0,
					FeedbackFormsPage::RETURN_ARG => $back > 0 ? $back : (int) $post->ID,
				)
			);
			if ( '' !== $title ) {
				echo '<input type="hidden" name="' . esc_attr( self::KEEP_COURSE ) . '" value="' . esc_attr( (string) $preset ) . '" />';
			}
			if ( $back > 0 ) {
				echo '<input type="hidden" name="' . esc_attr( self::KEEP_RETURN ) . '" value="' . esc_attr( (string) $back ) . '" />';
			}
			echo '<p><a class="rooster-lms-button rooster-lms-button--secondary rooster-lms-button--sm rooster-lms-feedback-attach" href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a></p>';
			if ( ! $unit->is_active() ) {
				echo '<p class="description">' . esc_html__( 'Learners are asked it once the quiz is published.', 'rooster-lms' ) . '</p>';
			}
		}
		echo '</div>';
	}

	private static function course_link( ?array $entry, int $course_id ): string {
		$title = null === $entry ? '#' . $course_id : (string) $entry['title'];
		$post  = null === $entry ? 0 : (int) $entry['post_id'];
		if ( $post > 0 && current_user_can( 'edit_post', $post ) ) {
			$link = (string) get_edit_post_link( $post, 'raw' );
			if ( '' !== $link ) {
				return '<a href="' . esc_url( $link . '#rooster-lms-connections' ) . '">' . esc_html( $title ) . '</a>';
			}
		}
		return esc_html( $title );
	}

	private function render_settings( QuizSettings $s, bool $editable ): void {
		echo '<h3>' . esc_html__( 'Settings', 'rooster-lms' ) . '</h3>';
		$reviews = self::review_labels();
		if ( ! $editable ) {
			echo '<dl class="rooster-lms-settings-readonly">';
			printf( '<dt>%1$s</dt><dd data-mode="%2$s">%3$s</dd>', esc_html__( 'Mode', 'rooster-lms' ), esc_attr( $s->mode->slug() ), esc_html( $s->mode->label() ) );
			printf( '<dt>%1$s</dt><dd>%2$s</dd>', esc_html__( 'Pass mark', 'rooster-lms' ), esc_html( QuizScreens::pass_mark( $s->mode, $s->pass_percent ) ) );
			printf( '<dt>%1$s</dt><dd>%2$s</dd>', esc_html__( 'Attempts', 'rooster-lms' ), esc_html( null === $s->max_attempts ? __( 'Unlimited', 'rooster-lms' ) : number_format_i18n( $s->max_attempts ) ) );
			printf(
				'<dt>%1$s</dt><dd>%2$s</dd>',
				esc_html__( 'Time limit', 'rooster-lms' ),
				esc_html(
					null === $s->time_limit_sec ? __( 'None', 'rooster-lms' ) : sprintf(
						/* translators: %s: number of minutes. */
						_n( '%s minute', '%s minutes', (int) ceil( $s->time_limit_sec / 60 ), 'rooster-lms' ),
						number_format_i18n( (int) ceil( $s->time_limit_sec / 60 ) )
					)
				)
			);
			printf( '<dt>%1$s</dt><dd>%2$s</dd>', esc_html__( 'After an attempt the learner sees', 'rooster-lms' ), esc_html( $reviews[ $s->review->value ] ?? '' ) );
			echo '</dl>';
			return;
		}
		echo '<table class="form-table" role="presentation"><tbody>';
		echo '<tr><th scope="row">' . esc_html__( 'Mode', 'rooster-lms' ) . '</th><td><fieldset class="rooster-lms-quiz-modes"><legend class="screen-reader-text">' . esc_html__( 'Mode', 'rooster-lms' ) . '</legend>';
		foreach ( self::mode_labels() as $slug => $label ) {
			printf(
				'<label><input type="radio" name="%1$s[mode]" value="%2$s"%3$s /> <strong>%4$s</strong> %5$s</label><br />',
				esc_attr( self::FIELD ),
				esc_attr( $slug ),
				checked( $s->mode->slug(), $slug, false ),
				esc_html( $label[0] ),
				esc_html( $label[1] )
			);
		}
		echo '<p class="description">' . esc_html__( 'Changing the mode, the pass mark or the attempts allowed later keeps every earlier result: attempts keep the rules they started with. Re-evaluate the quiz to apply the new rules to earlier attempts.', 'rooster-lms' ) . '</p></fieldset></td></tr>';
		printf(
			'<tr><th scope="row"><label for="rooster-lms-quiz-pass">%1$s</label></th><td><input type="number" id="rooster-lms-quiz-pass" name="%2$s[pass_percent]" value="%3$s" min="0" max="100" step="1" class="small-text" aria-describedby="rooster-lms-quiz-pass-help" /> %% <p class="description" id="rooster-lms-quiz-pass-help">%4$s</p></td></tr>',
			esc_html__( 'Pass mark', 'rooster-lms' ),
			esc_attr( self::FIELD ),
			esc_attr( null === $s->pass_percent ? '' : (string) $s->pass_percent ),
			esc_html__( 'Empty: any submitted attempt passes. Essays count once they are graded. Practice and survey quizzes have no pass mark.', 'rooster-lms' )
		);
		printf(
			'<tr><th scope="row"><label for="rooster-lms-quiz-attempts">%1$s</label></th><td><input type="number" id="rooster-lms-quiz-attempts" name="%2$s[max_attempts]" value="%3$s" min="1" max="65535" step="1" class="small-text" aria-describedby="rooster-lms-quiz-attempts-help" /><p class="description" id="rooster-lms-quiz-attempts-help">%4$s</p></td></tr>',
			esc_html__( 'Attempts', 'rooster-lms' ),
			esc_attr( self::FIELD ),
			esc_attr( null === $s->max_attempts ? '' : (string) $s->max_attempts ),
			esc_html__( 'Attempts per learner in each round of the course. Empty: unlimited.', 'rooster-lms' )
		);
		printf(
			'<tr><th scope="row"><label for="rooster-lms-quiz-time">%1$s</label></th><td><input type="number" id="rooster-lms-quiz-time" name="%2$s[time_limit_min]" value="%3$s" min="1" max="%4$d" step="1" class="small-text" aria-describedby="rooster-lms-quiz-time-help" /> %5$s<p class="description" id="rooster-lms-quiz-time-help">%6$s</p></td></tr>',
			esc_html__( 'Time limit', 'rooster-lms' ),
			esc_attr( self::FIELD ),
			esc_attr( null === $s->time_limit_sec ? '' : (string) (int) ceil( $s->time_limit_sec / 60 ) ),
			(int) self::MAX_MINUTES,
			esc_html__( 'minutes', 'rooster-lms' ),
			esc_html__( 'Empty: no time limit. An attempt still open after the limit is closed with the answers given.', 'rooster-lms' )
		);
		$flags = array(
			'shuffle_questions' => array( $s->shuffle_questions, __( 'Show the questions in a different order in each attempt', 'rooster-lms' ) ),
			'shuffle_options'   => array( $s->shuffle_options, __( 'Show the answer options in a different order in each attempt', 'rooster-lms' ) ),
			'retake_after_pass' => array( $s->retake_after_pass, __( 'Learners may take the quiz again after passing it', 'rooster-lms' ) ),
			'require_all'       => array( $s->require_all, __( 'Every question is required: learners must answer all of them before they submit', 'rooster-lms' ) ),
		);
		echo '<tr><th scope="row">' . esc_html__( 'Options', 'rooster-lms' ) . '</th><td><fieldset><legend class="screen-reader-text">' . esc_html__( 'Options', 'rooster-lms' ) . '</legend>';
		echo '<input type="hidden" name="' . esc_attr( self::FIELD ) . '[flags_present]" value="1" />';
		foreach ( $flags as $key => $flag ) {
			printf(
				'<label><input type="checkbox" id="rooster-lms-quiz-%1$s" name="%2$s[%3$s]" value="1"%4$s /> %5$s</label><br />',
				esc_attr( str_replace( '_', '-', $key ) ),
				esc_attr( self::FIELD ),
				esc_attr( $key ),
				checked( $flag[0], true, false ),
				esc_html( $flag[1] )
			);
		}
		echo '</fieldset></td></tr>';
		$scales = Services::grade_scales()->all();
		if ( array() !== $scales ) {
			printf( '<tr><th scope="row"><label for="rooster-lms-quiz-grade-scale">%1$s</label></th><td><select id="rooster-lms-quiz-grade-scale" name="%2$s[grade_scale_id]"><option value="0">%3$s</option>', esc_html__( 'Grade scale', 'rooster-lms' ), esc_attr( self::FIELD ), esc_html__( 'The course scale, else the site default', 'rooster-lms' ) );
			foreach ( $scales as $scale ) {
				printf( '<option value="%1$d"%2$s>%3$s</option>', (int) $scale->id, selected( (int) $s->grade_scale_id, $scale->id, false ), esc_html( $scale->name ) );
			}
			echo '</select></td></tr>';
		}
		printf( '<tr><th scope="row"><label for="rooster-lms-quiz-review">%1$s</label></th><td><select id="rooster-lms-quiz-review" name="%2$s[review]">', esc_html__( 'After an attempt the learner sees', 'rooster-lms' ), esc_attr( self::FIELD ) );
		foreach ( $reviews as $value => $label ) {
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $value ), selected( $s->review->value, $value, false ), esc_html( $label ) );
		}
		echo '</select></td></tr>';
		echo '</tbody></table>';
	}

	private function render_delivery( QuizSettings $s, Unit $unit, bool $editable ): void {
		$p          = $s->policy;
		$delivery   = $p->delivery ?? Delivery::ALL;
		$disclosure = $p->disclosure ?? Disclosure::AFTER_ATTEMPT;
		$sealed     = $p->sealed_progress ?? SealedProgress::CONTINUE;
		$forward    = Disclosure::AFTER_EACH_QUESTION === $disclosure || null !== $p->question_time_sec;
		$overrides  = self::overrides( $unit->id );
		$adaptive = array() !== Services::banks()->adaptive( $unit->id );
		echo '<h3 id="rooster-lms-quiz-delivery">' . esc_html__( 'Delivery, timing and results', 'rooster-lms' ) . '</h3>';
		echo '<div class="rooster-lms-quiz-delivery" data-delivery="' . esc_attr( $delivery->slug() ) . '" data-disclosure="' . esc_attr( $disclosure->slug() ) . '" data-sealed-progress="' . esc_attr( $sealed->slug() ) . '">';
		if ( ! $editable ) {
			echo '<dl class="rooster-lms-settings-readonly">';
			printf( '<dt>%1$s</dt><dd>%2$s</dd>', esc_html__( 'Delivery', 'rooster-lms' ), esc_html( $delivery->label() ) );
			printf( '<dt>%1$s</dt><dd>%2$s</dd>', esc_html__( 'Default time per question', 'rooster-lms' ), esc_html( null === $p->question_time_sec ? __( 'None', 'rooster-lms' ) : PolicyForm::value_text( 'question_time_sec', $p->question_time_sec ) ) );
			printf( '<dt>%1$s</dt><dd>%2$s</dd>', esc_html__( 'When learners see results', 'rooster-lms' ), esc_html( $disclosure->label() ) );
			printf( '<dt>%1$s</dt><dd>%2$s</dd>', esc_html__( 'While results are not published', 'rooster-lms' ), esc_html( PolicyForm::sealed_labels()[ $sealed->slug() ] ?? '' ) );
			if ( $adaptive ) {
				printf( '<dt>%1$s</dt><dd>%2$s</dd>', esc_html__( 'Going back', 'rooster-lms' ), wp_kses( PolicyForm::adaptive_note(), Kses::admin() ) );
			}
			$fields = PolicyValues::extra_fields();
			foreach ( PolicyValues::extras_at( \RoosterLMS\Assessment\PolicyLevel::QUIZ ) as $key ) {
				if ( ! $fields[ $key ]['hidden'] ) {
					printf( '<dt>%1$s</dt><dd data-field="%2$s">%3$s</dd>', esc_html( $fields[ $key ]['label'] ), esc_attr( $key ), esc_html( PolicyForm::extra_text( $fields[ $key ], $p->extra( $key ) ?? $fields[ $key ]['default'] ) ) );
				}
			}
			echo '</dl>';
			echo wp_kses( self::overrides_html( $overrides ), Kses::admin() );
			echo '</div>';
			return;
		}
		$field = self::FIELD;
		echo '<input type="hidden" name="' . esc_attr( $field ) . '[policy_present]" value="1" />';
		echo '<table class="form-table" role="presentation"><tbody>';
		echo '<tr><th scope="row">' . esc_html__( 'Delivery', 'rooster-lms' ) . '</th><td><fieldset class="rooster-lms-quiz-delivery-modes"><legend class="screen-reader-text">' . esc_html__( 'Delivery', 'rooster-lms' ) . '</legend>';
		foreach ( array(
			Delivery::ALL->slug()        => __( 'All questions on one page, one submit.', 'rooster-lms' ),
			Delivery::SEQUENTIAL->slug() => __( 'The server shows one question at a time; questions not shown yet never reach the learner\'s browser.', 'rooster-lms' ),
		) as $slug => $help ) {
			$case = Delivery::from_slug( $slug ) ?? Delivery::ALL;
			printf(
				'<label class="rooster-lms-check"><input type="radio" name="%1$s[delivery]" value="%2$s"%3$s /> <strong>%4$s</strong> %5$s</label><br />',
				esc_attr( $field ),
				esc_attr( $slug ),
				checked( $delivery->slug(), $slug, false ),
				esc_html( $case->label() ),
				esc_html( $help )
			);
		}
		if ( Delivery::ALL === $delivery && null !== $p->question_time_sec ) {
			echo '<p class="description rooster-lms-notice-inline" data-note="limits_ignored">' . esc_html__( 'Time limits per question apply only when one question is shown at a time: with all questions on one page they are ignored.', 'rooster-lms' ) . '</p>';
		}
		echo '</fieldset></td></tr>';
		printf(
			'<tr><th scope="row">%1$s</th><td><input type="hidden" name="%2$s[allow_back_present]" value="1" /><label class="rooster-lms-check" for="rooster-lms-quiz-allow-back"><input type="checkbox" id="rooster-lms-quiz-allow-back" name="%2$s[allow_back]" value="1"%3$s%4$s aria-describedby="rooster-lms-quiz-allow-back-help" /> %5$s</label><p class="description" id="rooster-lms-quiz-allow-back-help">%6$s</p>%7$s</td></tr>',
			esc_html__( 'Going back', 'rooster-lms' ),
			esc_attr( $field ),
			checked( true === $p->allow_back, true, false ),
			disabled( $forward, true, false ),
			esc_html__( 'Learners may go back and change answers', 'rooster-lms' ),
			esc_html(
				$forward
					? __( 'Not available: questions with a time limit, or results after each question, are answered forward only. Learners cannot change an answer once it is given.', 'rooster-lms' )
					: __( 'One question at a time only. Timed questions and results after each question always go forward only.', 'rooster-lms' )
			),
			$adaptive ? wp_kses( PolicyForm::adaptive_note(), Kses::admin() ) : ''
		);
		if ( $forward && true === $p->allow_back ) {
			echo '<input type="hidden" name="' . esc_attr( $field ) . '[allow_back]" value="1" />';
		}
		printf(
			'<tr><th scope="row"><label for="rooster-lms-quiz-question-time">%1$s</label></th><td><input type="number" id="rooster-lms-quiz-question-time" name="%2$s[question_time_sec]" value="%3$s" min="%4$d" max="%5$d" step="1" class="small-text" aria-describedby="rooster-lms-quiz-question-time-help" /> %6$s<p class="description" id="rooster-lms-quiz-question-time-help">%7$s</p></td></tr>',
			esc_html__( 'Default time per question', 'rooster-lms' ),
			esc_attr( $field ),
			esc_attr( null === $p->question_time_sec ? '' : (string) $p->question_time_sec ),
			(int) PolicyValues::QUESTION_TIME_MIN,
			(int) PolicyValues::QUESTION_TIME_MAX,
			esc_html__( 'seconds', 'rooster-lms' ),
			esc_html__( 'Empty: untimed. A question block\'s own "Time to answer" wins. Essays and rating questions are never timed. Every answer\'s response time is recorded either way; a question that runs out of time counts as timed out.', 'rooster-lms' )
		);
		echo '<tr><th scope="row">' . esc_html__( 'When learners see results', 'rooster-lms' ) . '</th><td><fieldset class="rooster-lms-quiz-disclosure"><legend class="screen-reader-text">' . esc_html__( 'When learners see results', 'rooster-lms' ) . '</legend>';
		foreach ( array(
			Disclosure::AFTER_EACH_QUESTION->slug() => __( 'Show the correct answer after each question (one question at a time, forward only).', 'rooster-lms' ),
			Disclosure::AFTER_ATTEMPT->slug()       => __( 'After the attempt, as set under "After an attempt the learner sees".', 'rooster-lms' ),
			Disclosure::AFTER_WINDOW->slug()        => __( 'After the exam window closes, for the whole class: answers are marked at once and staff see them; learners see nothing until the release.', 'rooster-lms' ),
		) as $slug => $help ) {
			printf(
				'<label class="rooster-lms-check"><input type="radio" name="%1$s[disclosure]" value="%2$s"%3$s /> %4$s</label><br />',
				esc_attr( $field ),
				esc_attr( $slug ),
				checked( $disclosure->slug(), $slug, false ),
				esc_html( $help )
			);
		}
		if ( Disclosure::AFTER_WINDOW === $disclosure ) {
			echo '<p class="description" data-note="needs_window">' . esc_html__( 'Results after the window need a class end: set an exam window in the course box of each course that places this quiz, or give organisations cohorts. Without one, learners see their results after the attempt.', 'rooster-lms' ) . '</p>';
		}
		echo '</fieldset></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'While results are not published', 'rooster-lms' ) . '</th><td><fieldset class="rooster-lms-quiz-sealed-progress"><legend class="screen-reader-text">' . esc_html__( 'While results are not published', 'rooster-lms' ) . '</legend>';
		foreach ( PolicyForm::sealed_labels() as $slug => $label ) {
			printf(
				'<label class="rooster-lms-check"><input type="radio" name="%1$s[sealed_progress]" value="%2$s"%3$s /> %4$s</label><br />',
				esc_attr( $field ),
				esc_attr( $slug ),
				checked( $sealed->slug(), $slug, false ),
				esc_html( $label )
			);
		}
		printf(
			'<p class="description rooster-lms-pass-mark-line" data-pass-mark="%1$s">%2$s</p>',
			esc_attr( null === $s->pass_percent ? '' : (string) $s->pass_percent ),
			esc_html(
				sprintf(
					/* translators: %s: the pass mark, e.g. 60 %, or "Any submitted attempt passes". */
					__( 'Pass mark of this quiz: %s. Organisations cannot change it.', 'rooster-lms' ),
					QuizScreens::pass_mark( $s->mode, $s->pass_percent )
				)
			)
		);
		echo '<p class="description">' . esc_html__( 'Applies only while results wait for the end of the exam window. Course completion, certificates and courses that require this one always wait for the release.', 'rooster-lms' ) . '</p>';
		if ( SealedProgress::IF_PASSED === $sealed ) {
			echo wp_kses( PolicyForm::warnings_html( null === $s->pass_percent && $s->mode->decides_result() ? array( 'if_passed_reveals', 'set_pass_mark' ) : array( 'if_passed_reveals' ) ), Kses::admin() );
		}
		echo '</fieldset></td></tr>';
		echo '</tbody></table>';
		echo wp_kses( PolicyForm::extras_html( $field . '[policy]', 'rooster-lms-quiz-policy', \RoosterLMS\Assessment\PolicyLevel::QUIZ, $p, PolicyForm::base( null, 0, 0, \RoosterLMS\Assessment\PolicyLevel::QUIZ ), false ), Kses::admin() );
		if ( ! $s->mode->scores() ) {
			echo '<p class="description">' . esc_html__( 'Survey quizzes are never timed and their answers are never withheld: there is nothing to disclose.', 'rooster-lms' ) . '</p>';
		}
		echo wp_kses( self::overrides_html( $overrides ), Kses::admin() );
		echo '</div>';
	}

	private static function overrides( int $unit_id ): array {
		if ( ! PolicyRepository::any() ) {
			return array();
		}
		$rows    = Db::rows( 'SELECT p.item_id, p.org_id, p.policy FROM %i p JOIN %i i ON i.id = p.item_id WHERE i.unit_id = %d', Db::table( 'assessment_policies' ), Db::table( 'items' ), $unit_id );
		$rows    = array_merge( $rows, Db::rows( 'SELECT item_id, org_id, policy FROM %i WHERE item_id = 0 AND org_id > 0', Db::table( 'assessment_policies' ) ) );
		$courses = array();
		$orgs    = array();
		foreach ( $rows as $row ) {
			foreach ( PolicyValues::from_json( (string) $row['policy'] )->set_fields() as $field ) {
				if ( 0 === (int) $row['org_id'] ) {
					$courses[ $field ][ (int) $row['item_id'] ] = true;
				} else {
					$orgs[ $field ][ (int) $row['org_id'] ] = true;
				}
			}
		}
		$out = array();
		foreach ( array_merge( PolicyValues::FIELDS, array_keys( PolicyValues::extra_fields() ) ) as $field ) {
			$c = count( $courses[ $field ] ?? array() );
			$o = count( $orgs[ $field ] ?? array() );
			if ( $c + $o > 0 ) {
				$out[ $field ] = array(
					'courses' => $c,
					'orgs'    => $o,
				);
			}
		}
		return $out;
	}

	private static function overrides_html( array $overrides ): string {
		if ( array() === $overrides ) {
			return '';
		}
		$labels = PolicyForm::field_labels();
		foreach ( PolicyValues::extra_fields() as $key => $descriptor ) {
			$labels[ $key ] = $descriptor['label'];
		}
		$html = '<ul class="rooster-lms-policy-overrides">';
		foreach ( $overrides as $field => $n ) {
			$parts = array();
			if ( $n['courses'] > 0 ) {
				/* translators: %s: number of course placements. */
				$parts[] = sprintf( _n( 'in %s course', 'in %s courses', $n['courses'], 'rooster-lms' ), number_format_i18n( $n['courses'] ) );
			}
			if ( $n['orgs'] > 0 ) {
				/* translators: %s: number of organisations. */
				$parts[] = sprintf( _n( 'in %s organisation', 'in %s organisations', $n['orgs'], 'rooster-lms' ), number_format_i18n( $n['orgs'] ) );
			}
			$html .= '<li data-field="' . esc_attr( $field ) . '" data-courses="' . esc_attr( (string) $n['courses'] ) . '" data-orgs="' . esc_attr( (string) $n['orgs'] ) . '">' . esc_html(
				sprintf(
					/* translators: 1: setting name, 2: where it is overridden, e.g. "in 2 organisations". */
					__( '%1$s: overridden %2$s.', 'rooster-lms' ),
					$labels[ $field ] ?? $field,
					implode( ', ', $parts )
				)
			) . '</li>';
		}
		return $html . '</ul>';
	}

	public static function mode_labels(): array {
		return array(
			QuizMode::GRADED->slug()   => array( QuizMode::GRADED->label(), __( 'Answers are marked; the pass mark decides passed or failed; the lesson completes by its rule in the course.', 'rooster-lms' ) ),
			QuizMode::PRACTICE->slug() => array( QuizMode::PRACTICE->label(), __( 'Answers are marked and the score is shown; no pass mark; the lesson completes when an attempt is submitted; never the final quiz of a course.', 'rooster-lms' ) ),
			QuizMode::SURVEY->slug()   => array( QuizMode::SURVEY->label(), __( 'Answers are recorded, nothing is marked and correct answers are optional; the lesson completes when an attempt is submitted.', 'rooster-lms' ) ),
			QuizMode::BANK->slug()     => array( QuizMode::BANK->label(), __( 'A store of questions that other quizzes draw from; it is never placed in a course or taken by learners.', 'rooster-lms' ) ),
		);
	}

	public static function review_labels(): array {
		return array(
			ReviewMode::SCORE->value           => __( 'The score only', 'rooster-lms' ),
			ReviewMode::ANSWERS->value         => __( 'Their answers, marked right or wrong', 'rooster-lms' ),
			ReviewMode::FULL_AFTER_PASS->value => __( 'Their answers; the correct answers once they pass or run out of attempts', 'rooster-lms' ),
			ReviewMode::FULL->value            => __( 'Their answers, the correct answers and the explanations', 'rooster-lms' ),
		);
	}

	private function render_questions( Unit $unit ): void {
		$all      = Services::quiz_repo()->questions( $unit->id, false );
		$active   = array_values( array_filter( $all, static fn( array $q ): bool => 1 === $q['state'] && $q['version_id'] > 0 ) );
		$versions = Services::quiz_repo()->versions( array_map( static fn( array $q ): int => $q['version_id'], $active ) );
		$removed  = count( $all ) - count( $active );
		$points   = 0.0;
		$types    = array();
		foreach ( $active as $q ) {
			$points                      += (float) ( $versions[ $q['version_id'] ]['points'] ?? 0 );
			$types[ $q['type']->label() ] = ( $types[ $q['type']->label() ] ?? 0 ) + 1;
		}
		echo '<h3>' . esc_html__( 'Questions', 'rooster-lms' ) . '</h3>';
		$summary = sprintf(
			/* translators: %s: number of questions. */
			_n( '%s question', '%s questions', count( $active ), 'rooster-lms' ),
			number_format_i18n( count( $active ) )
		) . ', ' . sprintf(
			/* translators: %s: number of points. */
			_n( '%s point in total', '%s points in total', (int) ceil( $points ), 'rooster-lms' ),
			number_format_i18n( $points, floor( $points ) === $points ? 0 : 2 )
		);
		echo '<p class="rooster-lms-quiz-summary" data-questions="' . esc_attr( (string) count( $active ) ) . '">' . esc_html( $summary ) . '</p>';
		if ( array() !== $active ) {
			$stale = Services::quiz_versions()->stale( $unit->id );
			$last  = self::last_changes( array_map( static fn( array $q ): int => $q['version_id'], $active ) );
			$body  = '';
			foreach ( $active as $i => $q ) {
				$version = $versions[ $q['version_id'] ] ?? null;
				$p       = null === $version ? 0.0 : (float) $version['points'];
				$change  = $last[ $q['version_id'] ] ?? null;
				$body   .= sprintf(
					'<tr data-question="%1$d"><td>%2$d</td><td>%3$s</td><td>%4$s</td><td>%5$s</td><td>%6$s</td><td>%7$s</td></tr>',
					(int) $q['id'],
					(int) $i + 1,
					esc_html( ( null === $version ? $q['type'] : $version['key']->type )->label() ),
					esc_html( number_format_i18n( $p, floor( $p ) === $p ? 0 : 2 ) ),
					null === $version ? '—' : '<a href="' . esc_url( QuizVersions::versions_url( $unit->id, (int) $q['id'] ) ) . '">' . esc_html( 'v' . number_format_i18n( (int) $version['version_no'] ) ) . '</a>',
					esc_html( VersionsPage::earlier( $stale[ $q['id'] ] ?? array() ) ),
					esc_html( null === $change ? '—' : QuizScreens::when( $change['at'] ) . ': ' . QuizScreens::changes( $change['changes'] ) )
				);
			}
			DataTable::display_bare(
				array(
					new Column( 'number', '#', false, 'end' ),
					__( 'Type', 'rooster-lms' ),
					new Column( 'points', __( 'Points', 'rooster-lms' ), false, 'end' ),
					__( 'Answer key version', 'rooster-lms' ),
					__( 'Earlier answers', 'rooster-lms' ),
					__( 'Last change', 'rooster-lms' ),
				),
				$body,
				'rooster-lms-questions'
			);
			echo '<p class="description rooster-lms-version-rules">' . esc_html__( 'Fixing the wording of a question, an option or an explanation, reordering, and translating never create a version: earlier results stay as they are and reviews show the corrected wording. Changing the correct answers, the type, the points or the set of options creates a new version, and saving re-aligns the earlier answers to it (scores, results and points follow).', 'rooster-lms' ) . '</p>';
			if ( array_key_exists( QuestionType::ESSAY->label(), $types ) ) {
				echo '<p class="description">' . esc_html__( 'Essays are graded by hand: attempts wait under Grading until course staff or an organisation manager grades them.', 'rooster-lms' ) . '</p>';
			}
		}
		if ( $removed > 0 ) {
			echo '<p class="rooster-lms-muted">' . esc_html(
				sprintf(
					/* translators: %s: number of questions. */
					_n( '%s question was removed from the quiz; earlier attempts keep it.', '%s questions were removed from the quiz; earlier attempts keep them.', $removed, 'rooster-lms' ),
					number_format_i18n( $removed )
				)
			) . '</p>';
		}
		$home     = (int) $unit->home_post_id;
		$problems = $home > 0 ? Services::question_parser()->parse( (string) get_post_field( 'post_content', $home, 'raw' ) )['problems'] : array();
		if ( array() !== $problems ) {
			echo '<div class="notice notice-error inline rooster-lms-box-notice rooster-lms-parse-problems"><p>' . esc_html__( 'These question blocks are not used until they are repaired:', 'rooster-lms' ) . '</p><ul>';
			foreach ( $problems as $problem ) {
				printf(
					'<li data-problem="%1$s" data-index="%2$d">%3$s</li>',
					esc_attr( $problem->code ),
					(int) $problem->index,
					esc_html(
						sprintf(
							/* translators: 1: position of the question block in the quiz, 2: what is wrong. */
							__( 'Question block %1$s: %2$s', 'rooster-lms' ),
							number_format_i18n( $problem->index + 1 ),
							$problem->message()
						)
					)
				);
			}
			echo '</ul></div>';
		}
	}

	private function render_attempts( Unit $unit, bool $editable ): void {
		$count = (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE unit_id = %d', Db::table( 'attempts' ), $unit->id );
		echo '<h3>' . esc_html__( 'Attempts', 'rooster-lms' ) . '</h3><p class="rooster-lms-quiz-attempts" data-attempts="' . esc_attr( (string) $count ) . '">';
		echo esc_html(
			sprintf(
				/* translators: %s: number of attempts. */
				_n( '%s attempt so far.', '%s attempts so far.', $count, 'rooster-lms' ),
				number_format_i18n( $count )
			)
		);
		if ( $editable ) {
			echo ' <a href="' . esc_url( AdminModule::page_url( AdminModule::ATTEMPTS_SLUG, array( 'quiz' => $unit->id ) ) ) . '">' . esc_html__( 'View attempts', 'rooster-lms' ) . '</a>';
			echo ' | <a href="' . esc_url( AdminModule::page_url( AdminModule::VERSIONS_SLUG, array( 'quiz' => $unit->id ) ) ) . '">' . esc_html__( 'Question versions', 'rooster-lms' ) . '</a>';
			echo ' | <a href="' . esc_url( AdminModule::page_url( AdminModule::REGRADE_SLUG, array( 'quiz' => $unit->id ) ) ) . '">' . esc_html__( 'Regrade after changing an answer key', 'rooster-lms' ) . '</a>';
		}
		echo '</p>';
		if ( 0 === $count ) {
			return;
		}
		$graded = ReevaluatePage::graded_with( $unit->id );
		if ( array() !== $graded ) {
			$parts = array();
			foreach ( $graded as $row ) {
				$parts[] = sprintf(
					/* translators: 1: quiz mode, 2: pass mark, 3: number of attempts with its noun. */
					__( '%1$s, pass mark %2$s (%3$s)', 'rooster-lms' ),
					$row['mode']->label(),
					QuizScreens::pass_mark( $row['mode'], $row['pass_percent'] ),
					/* translators: %s: number of attempts. */
					sprintf( _n( '%s attempt', '%s attempts', $row['n'], 'rooster-lms' ), number_format_i18n( $row['n'] ) )
				);
			}
			/* translators: %s: list of rules with attempt counts. */
			echo '<p class="rooster-lms-graded-with">' . esc_html( sprintf( __( 'Attempts so far were graded with: %s.', 'rooster-lms' ), implode( '; ', $parts ) ) ) . '</p>';
		}
		$pending = Services::reevaluations()->pending( $unit->id );
		echo '<p class="rooster-lms-muted">' . esc_html__( 'Earlier attempts keep their results when you change the rules.', 'rooster-lms' ) . '</p>';
		echo wp_kses( ReevaluatePage::pending_html( $pending ), Kses::admin() );
		if ( $editable && ReevaluatePage::has_pending( $pending ) ) {
			echo '<p><a class="button" href="' . esc_url( QuizVersions::reevaluate_url( $unit->id ) ) . '">' . esc_html__( 'Re-evaluate…', 'rooster-lms' ) . '</a></p>';
		}
	}

	private static function last_changes( array $version_ids ): array {
		$version_ids = array_values( array_filter( array_map( 'intval', $version_ids ), static fn( int $id ): bool => $id > 0 ) );
		if ( array() === $version_ids ) {
			return array();
		}
		$out = array();
		foreach ( Db::rows( 'SELECT id, created_at, changes FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $version_ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'question_versions' ) ), $version_ids ) ) as $row ) {
			$out[ (int) $row['id'] ] = array(
				'at'      => (string) $row['created_at'],
				'changes' => \RoosterLMS\Assessment\VersionChange::slugs( (int) $row['changes'] ),
			);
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
		$unit                   = self::unit( $post_id );
		if ( null === $unit ) {
			return;
		}
		if ( (int) $unit->home_post_id <= 0 || ! current_user_can( 'edit_post', (int) $unit->home_post_id ) ) {
			$this->notices[ $post_id ] = ErrorCode::FORBIDDEN->value;
			return;
		}
		$current = Services::quizzes()->settings( $unit->id );
		$review  = ReviewMode::tryFrom( $in['review'] ) ?? $current->review;
		$mode    = QuizMode::from_slug( $in['mode'] ) ?? $current->mode;
		$flags   = $in['flags_present'];
		$synced  = Services::quiz_sync()->last_result( $post_id );
		if ( null !== $synced && (int) $synced['versions_created'] > 0 ) {
			$this->notices[ $post_id ] = 'quiz_versions_created';
			$this->counts[ $post_id ]  = array( (int) $synced['versions_created'], (int) $synced['reworded'] );
		}
		try {
			$s = new QuizSettings(
				$in['pass_percent'],
				$in['max_attempts'],
				null === $in['time_limit_min'] ? null : $in['time_limit_min'] * 60,
				$flags ? $in['shuffle_questions'] : $current->shuffle_questions,
				$flags ? $in['shuffle_options'] : $current->shuffle_options,
				$review,
				$flags ? $in['retake_after_pass'] : $current->retake_after_pass,
				$mode,
				$in['policy_present'] ? self::policy( $in, $current->policy ) : $current->policy,
				$flags ? $in['require_all'] : $current->require_all,
				null === $in['grade_scale_id'] ? $current->grade_scale_id : ( $in['grade_scale_id'] > 0 ? $in['grade_scale_id'] : null )
			);
			Services::quizzes()->update_settings( $unit->id, $s, Actor::admin( get_current_user_id() ) );
		} catch ( DomainError $e ) {
			$this->notices[ $post_id ] = AdminPost::error_key( $e, self::REASONS );
			unset( $this->counts[ $post_id ] );
		} catch ( DbError $e ) {
			$this->notices[ $post_id ] = ErrorCode::DB->value;
			unset( $this->counts[ $post_id ] );
		}
	}

	private static function policy( array $in, PolicyValues $current ): PolicyValues {
		$delivery               = Delivery::from_slug( (string) $in['delivery'] ) ?? ( $current->delivery ?? Delivery::ALL );
		$disclosure             = Disclosure::from_slug( (string) $in['disclosure'] ) ?? ( $current->disclosure ?? Disclosure::AFTER_ATTEMPT );
		$sealed                 = SealedProgress::from_slug( (string) $in['sealed_progress'] ) ?? ( $current->sealed_progress ?? SealedProgress::CONTINUE );
		$back                   = $in['allow_back_present'] ? ( $in['allow_back'] ? true : null ) : $current->allow_back;
		$a                      = $current->to_array();
		$a['delivery']          = Delivery::ALL === $delivery ? null : $delivery->slug();
		$a['allow_back']        = $back;
		$a['question_time_sec'] = $in['question_time_sec'];
		$a['disclosure']        = Disclosure::AFTER_ATTEMPT === $disclosure ? null : $disclosure->slug();
		$a['sealed_progress']   = SealedProgress::CONTINUE === $sealed ? null : $sealed->slug();
		$values = PolicyValues::from_array( $a, true );
		if ( is_array( $in['extra'] ) ) {
			$values = PolicyForm::parse( $in['extra'], array(), wp_timezone(), $values, \RoosterLMS\Assessment\PolicyLevel::QUIZ )[0];
		}
		return $values;
	}

	private function input( int $post_id ): ?array {
		if ( ! Request::posted_nonce_valid( self::NONCE_FIELD, self::nonce_action( $post_id ) ) ) {
			return null;
		}
		$raw    = Request::posted_array( self::FIELD );
		$number = static function ( $value ): ?int {
			if ( ! is_scalar( $value ) || '' === trim( (string) $value ) ) {
				return null;
			}
			$value = trim( (string) $value );
			return 1 === preg_match( '/^\d{1,9}$/', $value ) ? (int) $value : -1;
		};
		$time   = $number( $raw['time_limit_min'] ?? null );
		return array(
			'pass_percent'       => $number( $raw['pass_percent'] ?? null ),
			'max_attempts'       => $number( $raw['max_attempts'] ?? null ),
			'time_limit_min'     => null === $time ? null : ( $time >= 1 && $time <= self::MAX_MINUTES ? $time : (int) ( QuizService::MAX_TIME_LIMIT / 60 ) + 1 ),
			'flags_present'      => ! empty( $raw['flags_present'] ),
			'shuffle_questions'  => ! empty( $raw['shuffle_questions'] ),
			'shuffle_options'    => ! empty( $raw['shuffle_options'] ),
			'retake_after_pass'  => ! empty( $raw['retake_after_pass'] ),
			'require_all'        => ! empty( $raw['require_all'] ),
			'grade_scale_id'     => isset( $raw['grade_scale_id'] ) && is_scalar( $raw['grade_scale_id'] ) ? max( 0, (int) $raw['grade_scale_id'] ) : null,
			'review'             => is_scalar( $raw['review'] ?? null ) ? sanitize_key( (string) $raw['review'] ) : '',
			'mode'               => is_scalar( $raw['mode'] ?? null ) ? sanitize_key( (string) $raw['mode'] ) : '',
			'policy_present'     => ! empty( $raw['policy_present'] ),
			'delivery'           => is_scalar( $raw['delivery'] ?? null ) ? sanitize_key( (string) $raw['delivery'] ) : '',
			'allow_back_present' => ! empty( $raw['allow_back_present'] ),
			'allow_back'         => ! empty( $raw['allow_back'] ),
			'question_time_sec'  => $number( $raw['question_time_sec'] ?? null ),
			'disclosure'         => is_scalar( $raw['disclosure'] ?? null ) ? sanitize_key( (string) $raw['disclosure'] ) : '',
			'sealed_progress'    => is_scalar( $raw['sealed_progress'] ?? null ) ? sanitize_key( (string) $raw['sealed_progress'] ) : '',
			'extra'              => is_array( $raw['policy'] ?? null ) ? $raw['policy'] : null,
		);
	}
}

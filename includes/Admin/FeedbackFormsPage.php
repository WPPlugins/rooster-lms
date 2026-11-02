<?php

namespace RoosterLMS\Admin;

use RoosterLMS\Assessment\QuizMode;
use RoosterLMS\Assessment\QuizSettings;
use RoosterLMS\Content\ObjectState;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Content\UnitType;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Feedback\FeedbackForm;
use RoosterLMS\Feedback\FeedbackPrivacy;
use RoosterLMS\Feedback\FeedbackReport;
use RoosterLMS\Feedback\FeedbackScope;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Admin\Page;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Filter;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class FeedbackFormsPage {

	public const ACTIONS = array(
		'rooster_lms_feedback_form_save'    => 'save',
		'rooster_lms_feedback_form_archive' => 'archive',
		'rooster_lms_feedback_form_restore' => 'restore',
		'rooster_lms_feedback_form_delete'  => 'delete',
		'rooster_lms_feedback_forms_bulk'   => 'bulk',
		'rooster_lms_feedback_new_survey'   => 'new_survey',
		SurveyWizard::POST_ACTION           => 'wizard_save',
	);

	public const ACTION_NEW = 'new';

	public const ACTION_NEW_SURVEY = 'new_survey';

	public const RETURN_ARG = 'return_post';

	public const RETURN_CATEGORY_ARG = 'return_category';

	public const FORM_ID = 'rooster-lms-feedback-form';

	private const RETURN_ANCHORS = array(
		PostTypes::COURSE => 'rooster-lms-connections',
		PostTypes::QUIZ   => QuizMetaBox::ID,
	);

	public const VIEW_ARG = 'form_status';

	public const CAP = AdminModule::SETTINGS_CAP;

	public const PAGE = 'feedback_forms';

	public const LIMIT = 500;

	private const REASONS = array(
		'not_a_survey'   => 'feedback_not_a_survey',
		'scope'          => 'feedback_scope_invalid',
		'category'       => 'feedback_category_invalid',
		'privacy_locked' => 'feedback_privacy_locked',
		'unit_locked'    => 'feedback_unit_locked',
	);

	public function render(): void {
		AdminPost::require_cap( self::CAP );
		if ( SurveyWizard::ACTION === Request::key( 'action' ) ) {
			Page::open(
				self::PAGE,
				array(
					'class' => 'rooster-lms-feedback-forms rooster-lms-survey-wizard',
					'pin'   => false,
					'desc'  => __( 'Set up the satisfaction surveys of a programme: choose its course category, then the questionnaire asked after each chapter, each course, each module and the whole programme.', 'rooster-lms' ),
				)
			);
			SurveyWizard::render();
			Page::close();
			return;
		}
		$new_survey = self::ACTION_NEW_SURVEY === Request::key( 'action' );
		if ( $new_survey ) {
			AdminPost::require_cap( self::survey_cap() );
			Page::open(
				self::PAGE,
				array(
					'class' => 'rooster-lms-feedback-forms',
					'entry' => 'new_questionnaire',
					'pin'   => false,
				)
			);
			$this->render_new_survey();
			Page::close();
			return;
		}
		Page::open(
			self::PAGE,
			array(
				'class'   => 'rooster-lms-feedback-forms',
				'actions' => self::header_actions(),
			)
		);
		$this->render_body();
		Page::close();
	}

	public static function header_actions(): string {
		$actions = Ui::button(
			__( 'Attach a form', 'rooster-lms' ),
			'primary',
			array(
				'href' => self::attach_url(),
				'size' => 'sm',
			)
		);
		if ( self::can_create_survey() ) {
			$actions .= Ui::button(
				__( 'New questionnaire', 'rooster-lms' ),
				'outline',
				array(
					'href' => self::new_survey_url(),
					'size' => 'sm',
				)
			);
		}
		$actions .= Ui::button(
			__( 'Surveys wizard', 'rooster-lms' ),
			'outline',
			array(
				'href' => SurveyWizard::url(),
				'size' => 'sm',
			)
		);
		return $actions . Ui::button(
			__( 'Feedback report', 'rooster-lms' ),
			'outline',
			array(
				'href' => AdminModule::page_url( AdminModule::FEEDBACK_REPORT_SLUG ),
				'size' => 'sm',
			)
		);
	}

	public function render_body( string $page = self::PAGE, string $base = '', string $prefix = '' ): void {
		AdminPost::require_cap( self::CAP );
		$edit = Request::int( 'form' );
		$form = $edit > 0 ? Services::feedback_repo()->form( $edit ) : null;
		$this->render_form( $form, $page, $base, $prefix );
		$this->render_list( $page, $base, $prefix );
	}

	public static function attach_url( array $presets = array() ): string {
		$args = array( 'action' => self::ACTION_NEW );
		foreach ( array( 'unit', 'course', 'org', 'category', self::RETURN_ARG, self::RETURN_CATEGORY_ARG ) as $key ) {
			if ( (int) ( $presets[ $key ] ?? 0 ) > 0 ) {
				$args[ $key ] = (int) $presets[ $key ];
			}
		}
		return AdminModule::page_url( AdminModule::FEEDBACK_FORMS_SLUG, $args ) . '#' . self::FORM_ID;
	}

	public static function new_survey_url( int $course = 0, int $return_post = 0 ): string {
		$args = array( 'action' => self::ACTION_NEW_SURVEY );
		if ( $course > 0 ) {
			$args['course'] = $course;
		}
		if ( $return_post > 0 ) {
			$args[ self::RETURN_ARG ] = $return_post;
		}
		return AdminModule::page_url( AdminModule::FEEDBACK_FORMS_SLUG, $args );
	}

	public static function survey_cap(): string {
		$type = get_post_type_object( PostTypes::QUIZ );
		return null !== $type && is_string( $type->cap->create_posts ?? null ) ? $type->cap->create_posts : 'edit_posts';
	}

	public static function can_create_survey(): bool {
		return current_user_can( self::survey_cap() ); // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- the quiz post type's create_posts capability.
	}

	public static function return_url( int $post_id ): string {
		if ( $post_id <= 0 ) {
			return '';
		}
		$type = get_post_type( $post_id );
		if ( ! is_string( $type ) || ! isset( self::RETURN_ANCHORS[ $type ] ) || 'trash' === get_post_status( $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return '';
		}
		$link = (string) get_edit_post_link( $post_id, 'raw' );
		return '' === $link ? '' : $link . '#' . self::RETURN_ANCHORS[ $type ];
	}

	public static function return_category_url( int $category_id ): string {
		if ( $category_id <= 0 || ! current_user_can( 'manage_categories' ) ) {
			return '';
		}
		$terms = Services::category_repo()->terms_of( array( $category_id ) )[ $category_id ] ?? array();
		$term  = (int) ( $terms[ Switcher::current() ] ?? ( array() === $terms ? 0 : reset( $terms ) ) );
		$link  = $term > 0 ? get_edit_term_link( $term, \RoosterLMS\Categories\CategoryTaxonomy::COURSE->taxonomy() ) : '';
		return is_string( $link ) && '' !== $link ? html_entity_decode( $link, ENT_QUOTES ) . '#' . CategoryFeedback::ANCHOR : '';
	}

	private function render_new_survey(): void {
		$course = Request::int( 'course' );
		$return = Request::int( self::RETURN_ARG );
		$extra  = array();
		if ( $course > 0 ) {
			$extra['course'] = $course;
		}
		if ( $return > 0 ) {
			$extra[ self::RETURN_ARG ] = $return;
		}
		Card::open( self::PAGE, 'new_survey', array( 'pin' => false ) );
		echo wp_kses( \RoosterLMS\UI\Admin\FormTie::with_id( AdminPost::form( 'rooster_lms_feedback_new_survey', 0, $extra, 'rooster-lms-feedback-new-survey' ), 'rooster-lms-feedback-new-survey' ), Kses::admin() );
		echo wp_kses(
			Card::rows_html(
				array(
					\RoosterLMS\UI\Admin\Field::row(
						__( 'Title', 'rooster-lms' ),
						'<input type="text" id="rooster-lms-feedback-survey-title" name="title" class="regular-text" maxlength="190" required="required" autofocus="autofocus" value="' . esc_attr__( 'Feedback questionnaire', 'rooster-lms' ) . '" />',
						'',
						array( 'for' => 'rooster-lms-feedback-survey-title' )
					),
				)
			),
			Kses::admin()
		);
		echo '</form>';
		Card::footer();
		echo wp_kses(
			Ui::button(
				__( 'Create questionnaire', 'rooster-lms' ),
				'primary',
				array(
					'type' => 'submit',
					'name' => 'submit',
					'form' => 'rooster-lms-feedback-new-survey',
				)
			),
			Kses::admin()
		);
		echo ' ' . wp_kses( self::back_link( $return ), Kses::admin() );
		Card::note( __( 'Learners are never asked a questionnaire that is not attached: publish it, then attach it to a course.', 'rooster-lms' ) );
		Card::close();
	}

	public static function back_link( int $return_post ): string {
		$url = self::return_url( $return_post );
		if ( '' === $url ) {
			return '<a href="' . esc_url( self::list_url() ) . '">' . esc_html__( '← Feedback forms', 'rooster-lms' ) . '</a>';
		}
		return '<a class="rooster-lms-feedback-back" href="' . esc_url( $url ) . '">' . esc_html(
			sprintf(
				/* translators: %s: title of the course or quiz the user came from. */
				__( '← Back to “%s”', 'rooster-lms' ),
				Services::posts()->title( $return_post )
			)
		) . '</a>';
	}

	public function new_survey(): void {
		AdminPost::verify( 'rooster_lms_feedback_new_survey', self::survey_cap() );
		$title  = Request::posted_text( 'title' );
		$course = Request::posted_int( 'course' );
		$return = Request::posted_int( self::RETURN_ARG );
		$post   = wp_insert_post(
			array(
				'post_type'   => PostTypes::QUIZ,
				'post_status' => 'draft',
				'post_title'  => '' !== $title ? $title : __( 'Feedback questionnaire', 'rooster-lms' ),
				'post_author' => get_current_user_id(),
			),
			true
		);
		if ( ! is_int( $post ) || $post <= 0 ) {
			AdminPost::redirect( self::new_survey_url( $course, $return ), ErrorCode::DB->value );
			return;
		}
		$unit   = Services::courses()->ensure_unit_for_post( $post );
		$result = $unit > 0
			? AdminPost::attempt(
				static function () use ( $unit ): string {
					Services::quizzes()->update_settings( $unit, new QuizSettings( mode: QuizMode::SURVEY ), AdminPost::actor() );
					return '';
				}
			)
			: array( ErrorCode::INVALID->value, array() );
		$args   = array();
		if ( $course > 0 ) {
			$args['course'] = $course;
		}
		if ( $return > 0 ) {
			$args[ self::RETURN_ARG ] = $return;
		}
		$link = (string) get_edit_post_link( $post, 'raw' );
		AdminPost::redirect( '' === $link ? self::list_url() : add_query_arg( $args, $link ), $result[0], $result[1] );
	}

	private function render_list( string $page = self::PAGE, string $base = '', string $prefix = '' ): void {
		$all      = Services::feedback_repo()->all( true, 0 );
		$archived = 'archived' === Request::key( self::VIEW_ARG );
		$forms    = array_values( array_filter( $all, static fn( FeedbackForm $f ): bool => $archived !== $f->is_active() ) );
		$list     = '' !== $base ? $base : self::list_url();
		$views    = StateViews::table(
			$list,
			self::VIEW_ARG,
			array(
				'active'   => array(
					'label' => __( 'Active', 'rooster-lms' ),
					'count' => count( array_filter( $all, static fn( FeedbackForm $f ): bool => $f->is_active() ) ),
				),
				'archived' => array(
					'label' => __( 'Archived', 'rooster-lms' ),
					'count' => count( array_filter( $all, static fn( FeedbackForm $f ): bool => ! $f->is_active() ) ),
				),
			),
			$archived ? 'archived' : 'active'
		);
		$lang     = Names::display_language();
		$units    = Services::posts()->titles( ObjectType::UNIT, array_map( static fn( FeedbackForm $f ): int => $f->unit_id, $forms ), $lang );
		$courses  = Services::posts()->titles( ObjectType::COURSE, array_values( array_filter( array_map( static fn( FeedbackForm $f ): int => $f->course_id, $forms ) ) ), $lang );
		$orgs     = Services::org_repo()->names( array_values( array_filter( array_map( static fn( FeedbackForm $f ): int => $f->org_id, $forms ) ) ), $lang );
		$cats     = array();
		foreach ( Services::category_resolver()->nodes( array_values( array_unique( array_filter( array_map( static fn( FeedbackForm $f ): int => $f->category_id, $forms ) ) ) ), Switcher::current() ) as $id => $node ) {
			$cats[ (int) $id ] = (string) $node->name;
		}
		$counts   = self::response_counts( array_map( static fn( FeedbackForm $f ): int => $f->id, $forms ) );
		$rows     = array();
		foreach ( $forms as $f ) {
			$title  = (string) ( $units[ $f->unit_id ]['title'] ?? '' );
			$shown  = '' !== $title ? $title : __( '(no title)', 'rooster-lms' );
			$org    = 0 === $f->org_id ? __( 'Every organisation', 'rooster-lms' ) : ( $orgs[ $f->org_id ] ?? '#' . $f->org_id );
			$course = 0 === $f->course_id ? __( 'Every course', 'rooster-lms' ) : (string) ( $courses[ $f->course_id ]['title'] ?? '#' . $f->course_id );
			if ( $f->category_id > 0 ) {
				/* translators: %s: course category (a programme or module). */
				$course = sprintf( __( 'Every course of %s', 'rooster-lms' ), $cats[ $f->category_id ] ?? '#' . $f->category_id );
			}
			$where  = FeedbackScope::where( $f->scope );
			$url    = add_query_arg( 'form', $f->id, $list );
			$rows[] = Tables\ScreenTable::row_of(
				sprintf(
					'<tr data-form="%1$d" data-state="%2$s">%13$s<td><a href="%3$s">%4$s</a>%14$s</td><td>%5$s</td><td>%6$s</td><td>%7$s</td><td>%8$s</td><td>%9$s</td><td>%10$s</td><td>%11$s</td><td>%12$s</td></tr>',
					(int) $f->id,
					$f->is_active() ? 'active' : 'archived',
					esc_url( $url ),
					esc_html( $shown ),
					esc_html( $where ),
					esc_html( $org ),
					esc_html( $course ),
					esc_html( $f->privacy->label() ),
					esc_html( $f->editable ? __( 'Until the course is completed', 'rooster-lms' ) : __( 'No', 'rooster-lms' ) ),
					esc_html( number_format_i18n( $f->position ) ),
					esc_html( number_format_i18n( $counts[ $f->id ] ?? 0 ) ),
					$f->is_active() ? esc_html__( 'Active', 'rooster-lms' ) : esc_html__( 'Archived', 'rooster-lms' ),
					/* translators: %s: the name of a feedback form (its questionnaire). */
					DataTable::check_cell( $f->id, sprintf( __( 'Select %s', 'rooster-lms' ), $shown ) ),
					RowActions::html(
						array_merge(
							array( RowActions::edit( $url ) ),
							self::questionnaire_links( $f->unit_id, (int) ( $units[ $f->unit_id ]['post_id'] ?? 0 ) ),
							array(
								$f->is_active() ? RowActions::archive( 'rooster_lms_feedback_form_archive', $f->id ) : RowActions::restore( 'rooster_lms_feedback_form_restore', $f->id ),
								RowActions::delete( 'rooster_lms_feedback_form_delete', $f->id, $shown ),
							)
						)
					)
				),
				array(
					'form'      => $title,
					'org'       => $org,
					'course'    => $course,
					'position'  => $f->position,
					'responses' => $counts[ $f->id ] ?? 0,
				),
				$title . ' ' . $org . ' ' . $course,
				array(
					'privacy' => $f->privacy->slug(),
				)
			);
		}
		$privacy = array( '' => __( 'Any privacy', 'rooster-lms' ) );
		foreach ( FeedbackPrivacy::cases() as $p ) {
			$privacy[ $p->slug() ] = $p->label();
		}
		Card::open( $page, $prefix . 'list', array( 'flush' => true ) );
		DataTable::display(
			( new Tables\ScreenTable(
				'admin.feedback-forms',
				array(
					new Column( 'form', __( 'Form', 'rooster-lms' ), true, 'start', false ),
					new Column( 'where', __( 'Asked at', 'rooster-lms' ) ),
					new Column( 'org', __( 'Organisation', 'rooster-lms' ), true ),
					new Column( 'course', __( 'Course', 'rooster-lms' ), true ),
					new Column( 'privacy', __( 'Privacy', 'rooster-lms' ) ),
					new Column( 'editable', __( 'Learners may change', 'rooster-lms' ) ),
					new Column( 'position', _x( 'Order', 'sort position', 'rooster-lms' ), true, 'end' ),
					new Column( 'responses', __( 'Responses', 'rooster-lms' ), true, 'end' ),
					new Column( 'state', __( 'Status', 'rooster-lms' ) ),
				),
				$rows,
				array(
					'class'       => 'rooster-lms-feedback-forms-table',
					'caption'     => __( 'Attached forms', 'rooster-lms' ),
					'empty'       => $archived ? __( 'No archived feedback forms.', 'rooster-lms' ) : __( 'No feedback forms are attached yet.', 'rooster-lms' ),
					'cap'         => self::CAP,
					'search'      => __( 'Search forms', 'rooster-lms' ),
					'base'        => $archived ? add_query_arg( self::VIEW_ARG, 'archived', $list ) : $list,
					'paged'       => true,
					'filters'     => array(
						new Filter( 'privacy', __( 'Privacy', 'rooster-lms' ), $privacy ),
					),
					'bulk'        => Bulk::standard( $archived ? 'archived' : 'active' ),
					'bulk_fields' => Bulk::fields( 'rooster_lms_feedback_forms_bulk' ),
				)
			) )->with_views( $views )
		);
		Card::close();
	}

	private static function questionnaire_links( int $unit_id, int $post_id = 0 ): array {
		if ( $post_id <= 0 ) {
			$post_id = (int) ( Services::posts()->titles( ObjectType::UNIT, array( $unit_id ), Names::display_language() )[ $unit_id ]['post_id'] ?? 0 );
		}
		if ( $post_id <= 0 || ! current_user_can( 'edit_post', $post_id ) ) {
			return array();
		}
		return array( RowActions::link( __( 'Edit questions', 'rooster-lms' ), \RoosterLMS\Admin\Questions\QuestionRows::url( $unit_id ), false, 'questions' ) );
	}

	private static function questionnaire_buttons( int $unit_id ): string {
		$html = '';
		foreach ( self::questionnaire_links( $unit_id ) as $link ) {
			$html .= Ui::button(
				(string) $link['label'],
				'outline',
				array(
					'href' => (string) $link['url'],
					'size' => 'sm',
				)
			);
		}
		return $html;
	}

	public static function list_url( bool $archived = false ): string {
		return AdminModule::page_url( AdminModule::FEEDBACK_FORMS_SLUG, $archived ? array( self::VIEW_ARG => 'archived' ) : array() );
	}

	private static function presets(): array {
		return array(
			'unit'     => Request::int( 'unit' ),
			'course'   => Request::int( 'course' ),
			'org'      => Request::int( 'org' ),
			'category' => Request::int( 'category' ),
		);
	}

	private function render_form( ?FeedbackForm $f, string $page = self::PAGE, string $base = '', string $prefix = '' ): void {
		$surveys = self::surveys();
		$preset  = null === $f ? self::presets() : array(
			'unit'     => $f->unit_id,
			'course'   => $f->course_id,
			'org'      => $f->org_id,
			'category' => $f->category_id,
		);
		$return  = self::return_url( Request::int( self::RETURN_ARG ) );
		$back_to = Request::int( self::RETURN_CATEGORY_ARG );
		$card    = $prefix . ( null === $f ? 'attach' : 'edit' );
		$opts    = null === $f ? array() : array(
			'pin'     => false,
			'actions' => self::questionnaire_buttons( $f->unit_id ) . Ui::button(
				__( 'Attach another form', 'rooster-lms' ),
				'outline',
				array(
					'href' => '' !== $base ? $base : AdminModule::page_url( AdminModule::FEEDBACK_FORMS_SLUG ),
					'size' => 'sm',
				)
			),
		);
		if ( null === $f && $preset['unit'] > 0 && ! isset( $surveys[ $preset['unit'] ] ) ) {
			$surveys = self::unpublished_survey( $preset['unit'] ) + $surveys;
		}
		if ( array() === $surveys && null === $f ) {
			Card::open( $page, $card, $opts );
			Card::empty_state(
				__( 'There is no quiz in survey mode yet.', 'rooster-lms' ),
				__( 'Create a quiz, set its mode to Survey and add rating questions, then attach it here.', 'rooster-lms' ),
				self::can_create_survey() ? Ui::button(
					__( 'New questionnaire', 'rooster-lms' ),
					'primary',
					array(
						'href' => self::new_survey_url( $preset['course'], Request::int( self::RETURN_ARG ) ),
						'size' => 'sm',
					)
				) : ''
			);
			Card::close();
			return;
		}
		$extra = '' !== $return ? array( self::RETURN_ARG => Request::int( self::RETURN_ARG ) ) : array();
		if ( '' !== self::return_category_url( $back_to ) ) {
			$extra[ self::RETURN_CATEGORY_ARG ] = $back_to;
		}
		Card::open( $page, $card, $opts );
		echo wp_kses( '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="rooster-lms-feedback-form" id="' . esc_attr( self::FORM_ID ) . '">' . AdminPost::fields( 'rooster_lms_feedback_form_save', null === $f ? 0 : $f->id, $extra ), Kses::admin() );
		if ( '' !== $return ) {
			$back = (int) $extra[ self::RETURN_ARG ];
			echo '<div class="notice notice-info inline rooster-lms-feedback-return" data-return-post="' . esc_attr( (string) $back ) . '"><p>' . esc_html(
				sprintf(
					/* translators: %s: title of the course or quiz the user came from. */
					__( 'After saving you go back to “%s”.', 'rooster-lms' ),
					Services::posts()->title( $back )
				)
			) . ' ' . wp_kses( self::back_link( $back ), Kses::admin() ) . '</p></div>';
		}
		$focus = null === $f && ( self::ACTION_NEW === Request::key( 'action' ) || $preset['unit'] + $preset['course'] + $preset['org'] + $preset['category'] > 0 );
		if ( null !== $f && ! isset( $surveys[ $f->unit_id ] ) ) {
			$surveys = array( $f->unit_id => '#' . $f->unit_id ) + $surveys;
		}
		$units = '';
		foreach ( $surveys as $unit_id => $title ) {
			$units .= '<option value="' . esc_attr( (string) $unit_id ) . '"' . selected( $preset['unit'], $unit_id, false ) . '>' . esc_html( $title ) . '</option>';
		}
		$scope  = null === $f ? ( $preset['category'] > 0 ? FeedbackScope::COURSE_END->value : FeedbackScope::ALL ) : $f->scope;
		$scopes = '';
		$br     = \RoosterLMS\UI\Ui::kit_markup() ? '' : '<br />';
		foreach ( FeedbackScope::cases() as $s ) {
			$scopes .= \RoosterLMS\UI\Ui::check( '<input type="checkbox" name="scope[]" value="' . esc_attr( $s->slug() ) . '"' . checked( $s->in( $scope ), true, false ) . ' />', esc_html( $s->label() ) ) . $br;
		}
		$orgs = '<option value="0">' . esc_html__( 'Every organisation', 'rooster-lms' ) . '</option>';
		foreach ( Services::org_repo()->names_page( 0, self::LIMIT, \RoosterLMS\I18n\Names::display_language() ) as $id => $name ) {
			$orgs .= '<option value="' . esc_attr( (string) $id ) . '"' . selected( $preset['org'], $id, false ) . '>' . esc_html( $name ) . '</option>';
		}
		$active = array_slice( Services::course_repo()->active_ids(), 0, self::LIMIT );
		if ( $preset['course'] > 0 && ! in_array( $preset['course'], $active, true ) && null !== Services::course_repo()->get( $preset['course'] ) ) {
			array_unshift( $active, $preset['course'] );
		}
		$titles  = Services::posts()->titles( ObjectType::COURSE, $active, Switcher::current() );
		$courses = '<option value="0">' . esc_html__( 'Every course', 'rooster-lms' ) . '</option>';
		foreach ( $active as $id ) {
			$courses .= '<option value="' . esc_attr( (string) $id ) . '"' . selected( $preset['course'], $id, false ) . '>' . esc_html( (string) ( $titles[ $id ]['title'] ?? '#' . $id ) ) . '</option>';
		}
		$tree       = Services::category_repo()->tree( \RoosterLMS\Categories\CategoryTaxonomy::COURSE );
		$tree_names = array();
		foreach ( Services::category_resolver()->nodes( array_map( static fn( $c ): int => (int) $c->id, $tree ), Switcher::current() ) as $id => $node ) {
			$tree_names[ (int) $id ] = (string) $node->name;
		}
		$categories = '<option value="0">' . esc_html__( 'None: the course above, or every course', 'rooster-lms' ) . '</option>';
		foreach ( $tree as $c ) {
			$categories .= '<option value="' . esc_attr( (string) $c->id ) . '"' . selected( $preset['category'], $c->id, false ) . '>' . esc_html( str_repeat( '— ', max( 0, $c->depth ) ) . ( $tree_names[ $c->id ] ?? '#' . $c->id ) ) . '</option>';
		}
		$privacy = null === $f ? FeedbackPrivacy::CONFIDENTIAL : $f->privacy;
		$radios  = '';
		foreach ( FeedbackPrivacy::cases() as $p ) {
			$radios .= \RoosterLMS\UI\Ui::check( '<input type="radio" name="privacy" value="' . esc_attr( $p->slug() ) . '"' . checked( $privacy === $p, true, false ) . ' />', esc_html( $p->label() ) ) . $br;
		}
		$rows = array(
			\RoosterLMS\UI\Admin\Field::row(
				__( 'Questionnaire', 'rooster-lms' ),
				'<select id="rooster-lms-feedback-unit" name="unit" required' . ( $focus ? ' autofocus="autofocus"' : '' ) . ' aria-describedby="rooster-lms-feedback-unit-help">' . $units . '</select>',
				__( 'Quizzes in survey mode. Mark a rating question as self-assessment ("how well do you think you did") to compare it with the chapter\'s quiz scores in the report.', 'rooster-lms' ),
				array( 'for' => 'rooster-lms-feedback-unit' )
			),
			\RoosterLMS\UI\Admin\Field::row(
				__( 'Asked at', 'rooster-lms' ),
				\RoosterLMS\UI\Ui::checks( $scopes ),
				__( 'A chapter is a section of the course; a course without sections asks only at its end. The ends of each subcategory (a module) and of the whole category (the programme) need a course category below: the form is asked once the learner has completed every course of it.', 'rooster-lms' ),
				array( 'id' => 'rooster-lms-feedback-scope-row' )
			),
			\RoosterLMS\UI\Admin\Field::row(
				__( 'Organisation', 'rooster-lms' ),
				'<select id="rooster-lms-feedback-org" name="org" aria-describedby="rooster-lms-feedback-org-help">' . $orgs . '</select>',
				__( 'One organisation: an extra form only its learners answer, besides the forms for every organisation.', 'rooster-lms' ),
				array( 'for' => 'rooster-lms-feedback-org' )
			),
			\RoosterLMS\UI\Admin\Field::row( __( 'Course', 'rooster-lms' ), '<select id="rooster-lms-feedback-course" name="course">' . $courses . '</select>', '', array( 'for' => 'rooster-lms-feedback-course' ) ),
			\RoosterLMS\UI\Admin\Field::row(
				__( 'Course category', 'rooster-lms' ),
				'<select id="rooster-lms-feedback-category" name="category" aria-describedby="rooster-lms-feedback-category-help">' . $categories . '</select>',
				__( 'A programme or one of its modules: the form is asked in every course of the category and its subcategories (choose "Every course" above). A subcategory\'s own forms are asked besides its parent\'s.', 'rooster-lms' ),
				array( 'for' => 'rooster-lms-feedback-category' )
			),
			\RoosterLMS\UI\Admin\Field::row(
				__( 'Privacy', 'rooster-lms' ),
				\RoosterLMS\UI\Ui::checks( $radios ),
				sprintf(
					/* translators: %s: the smallest group size. */
					__( 'Confidential: responses are stored with the learner (one response each, export and erasure work), but managers and admins see only combined results of at least %s people and comments without names. Attributed: managers see who answered what. Learners are told which applies. A confidential form that has responses cannot become attributed.', 'rooster-lms' ),
					number_format_i18n( FeedbackReport::min_group() )
				),
				array( 'id' => 'rooster-lms-feedback-privacy-row' )
			),
			\RoosterLMS\UI\Admin\Field::row(
				__( 'Changing a response', 'rooster-lms' ),
				\RoosterLMS\UI\Ui::check( '<input type="checkbox" name="editable" value="1"' . checked( null !== $f && $f->editable, true, false ) . ' />', esc_html__( 'Learners may change their response until they complete the course', 'rooster-lms' ) ),
				'',
				array(
					'id'     => 'rooster-lms-feedback-editable-row',
					'layout' => 'check',
				)
			),
			\RoosterLMS\UI\Admin\Field::row(
				_x( 'Order', 'sort position', 'rooster-lms' ),
				'<input type="number" id="rooster-lms-feedback-position" name="position" value="' . ( null === $f ? 0 : (int) $f->position ) . '" min="0" max="65535" step="1" class="small-text" aria-describedby="rooster-lms-feedback-position-help" />',
				__( 'Several forms at one point show on one screen in this order.', 'rooster-lms' ),
				array( 'for' => 'rooster-lms-feedback-position' )
			),
		);
		if ( null !== $f ) {
			$rows[] = \RoosterLMS\UI\Admin\Field::row(
				__( 'Status', 'rooster-lms' ),
				'<select id="rooster-lms-feedback-state" name="state" aria-describedby="rooster-lms-feedback-state-help">'
					. '<option value="' . (int) FeedbackForm::ACTIVE . '"' . selected( $f->is_active(), true, false ) . '>' . esc_html__( 'Active', 'rooster-lms' ) . '</option>'
					. '<option value="' . (int) FeedbackForm::ARCHIVED . '"' . selected( $f->is_active(), false, false ) . '>' . esc_html__( 'Archived', 'rooster-lms' ) . '</option></select>',
				__( 'An archived form is no longer asked; its responses stay in the report.', 'rooster-lms' ),
				array( 'for' => 'rooster-lms-feedback-state' )
			);
		}
		echo wp_kses( Card::rows_html( $rows ), Kses::admin() );
		echo '</form>';
		Card::footer();
		echo wp_kses(
			Ui::button(
				null === $f ? __( 'Attach form', 'rooster-lms' ) : __( 'Save form', 'rooster-lms' ),
				'primary',
				array(
					'type' => 'submit',
					'name' => 'submit',
					'form' => self::FORM_ID,
				)
			),
			Kses::admin()
		);
		Card::close();
	}

	public function save(): void {
		$id     = AdminPost::verify( 'rooster_lms_feedback_form_save', self::CAP );
		$old    = $id > 0 ? Services::feedback_repo()->form( $id ) : null;
		$scope  = FeedbackScope::bits_of( Request::posted_keys( 'scope' ) );
		$state  = Request::posted_int( 'state' );
		$form   = new FeedbackForm(
			null === $old ? 0 : $old->id,
			Request::posted_int( 'unit' ),
			Request::posted_int( 'org' ),
			Request::posted_int( 'course' ),
			$scope,
			FeedbackPrivacy::from_slug( Request::posted_key( 'privacy' ) ) ?? FeedbackPrivacy::CONFIDENTIAL,
			Request::posted_flag( 'editable' ),
			min( 65536, Request::posted_int( 'position' ) ),
			null === $old ? FeedbackForm::ACTIVE : ( $state > 0 ? $state : $old->state ),
			Request::posted_int( 'category' )
		);
		$saved  = null;
		$result = AdminPost::attempt(
			static function () use ( $form, &$saved ): string {
				$saved = Services::feedback()->set_form( $form, AdminPost::actor() );
				return 'feedback_form_saved';
			},
			self::REASONS
		);
		$return = Request::posted_int( self::RETURN_ARG );
		$back   = $saved instanceof FeedbackForm ? self::return_url( $return ) : '';
		if ( '' === $back && $saved instanceof FeedbackForm ) {
			$back = self::return_category_url( Request::posted_int( self::RETURN_CATEGORY_ARG ) );
		}
		if ( '' !== $back ) {
			AdminPost::redirect( $back, $result[0], $result[1] );
			return;
		}
		$args = $saved instanceof FeedbackForm ? array( 'form' => $saved->id ) : ( $id > 0 ? array( 'form' => $id ) : array() );
		if ( ! $saved instanceof FeedbackForm && $id <= 0 ) {
			$args = array_filter(
				array(
					'action'                  => self::ACTION_NEW,
					'unit'                    => $form->unit_id,
					'course'                  => $form->course_id,
					'org'                     => $form->org_id,
					'category'                => $form->category_id,
					self::RETURN_ARG          => $return,
					self::RETURN_CATEGORY_ARG => Request::posted_int( self::RETURN_CATEGORY_ARG ),
				)
			);
		} elseif ( $return > 0 && '' !== self::return_url( $return ) ) {
			$args[ self::RETURN_ARG ] = $return;
		}
		AdminPost::redirect( AdminModule::page_url( AdminModule::FEEDBACK_FORMS_SLUG, $args ), $result[0], $result[1] );
	}

	public function wizard_save(): void {
		SurveyWizard::save();
	}

	public function archive(): void {
		RowHandlers::row(
			'rooster_lms_feedback_form_archive',
			self::CAP,
			static function ( int $id ): string {
				Services::feedback()->archive_form( $id, AdminPost::actor() );
				return 'object_archived';
			},
			self::list_url()
		);
	}

	public function restore(): void {
		RowHandlers::row(
			'rooster_lms_feedback_form_restore',
			self::CAP,
			static function ( int $id ): string {
				Services::feedback()->restore_form( $id, AdminPost::actor() );
				return 'object_restored';
			},
			self::list_url( true )
		);
	}

	public function delete(): void {
		RowHandlers::delete(
			'rooster_lms_feedback_form_delete',
			self::CAP,
			static fn( int $id ) => Services::feedback()->delete_form( $id, AdminPost::actor() ),
			self::list_url(),
			static fn( int $id ): string => self::archivable( $id ) ? 'rooster_lms_feedback_form_archive' : ''
		);
	}

	private static function archivable( int $id ): bool {
		return true === Services::feedback_repo()->form( $id )?->is_active();
	}

	public function bulk(): void {
		$actor   = AdminPost::actor();
		$service = Services::feedback();
		RowHandlers::bulk(
			'rooster_lms_feedback_forms_bulk',
			self::CAP,
			array(
				Bulk::ARCHIVE => static fn( int $id ) => $service->archive_form( $id, $actor ),
				Bulk::RESTORE => static fn( int $id ) => $service->restore_form( $id, $actor ),
				Bulk::DELETE  => static fn( int $id ) => $service->delete_form( $id, $actor ),
			),
			self::list_url(),
			name: static function ( int $id ): string {
				$form = Services::feedback_repo()->form( $id );
				return null === $form ? '' : \RoosterLMS\Feedback\FeedbackService::form_name( $form );
			},
			archivable: static fn( int $id ): bool => self::archivable( $id )
		);
	}

	public static function surveys(): array {
		$ids    = array_map( 'intval', Db::col( 'SELECT id FROM %i WHERE unit_type = %d AND quiz_mode = %d AND state = %d ORDER BY id DESC LIMIT %d', Db::table( 'units' ), UnitType::QUIZ->value, QuizMode::SURVEY->value, ObjectState::ACTIVE->value, self::LIMIT ) );
		$titles = Services::posts()->titles( ObjectType::UNIT, $ids, \RoosterLMS\I18n\Names::display_language() );
		$out    = array();
		foreach ( $ids as $id ) {
			$out[ $id ] = (string) ( $titles[ $id ]['title'] ?? '#' . $id );
		}
		return $out;
	}

	private static function unpublished_survey( int $unit_id ): array {
		$unit = Services::unit_repo()->get_many( array( $unit_id ) )[ $unit_id ] ?? null;
		if ( null === $unit || UnitType::QUIZ !== $unit->type || QuizMode::SURVEY->value !== $unit->quiz_mode || ObjectState::TRASHED === $unit->state ) {
			return array();
		}
		$title = (string) ( Services::posts()->titles( ObjectType::UNIT, array( $unit_id ), Names::display_language() )[ $unit_id ]['title'] ?? '#' . $unit_id );
		return array( $unit_id => $unit->is_active() ? $title : $title . ' ' . __( '(not published)', 'rooster-lms' ) );
	}

	public static function response_counts( array $form_ids ): array {
		$form_ids = array_values( array_filter( array_map( 'intval', $form_ids ) ) );
		if ( array() === $form_ids ) {
			return array();
		}
		$out = array();
		foreach ( Db::rows( 'SELECT form_id, COUNT(*) AS n FROM %i WHERE form_id IN (' . implode( ',', array_fill( 0, count( $form_ids ), '%d' ) ) . ') GROUP BY form_id', array_merge( array( Db::table( 'feedback_responses' ) ), $form_ids ) ) as $row ) {
			$out[ (int) $row['form_id'] ] = (int) $row['n'];
		}
		return $out;
	}
}

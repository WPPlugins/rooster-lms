<?php

namespace RoosterLMS\Admin;

use RoosterLMS\Categories\CategoryTaxonomy;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Feedback\FeedbackForm;
use RoosterLMS\Feedback\FeedbackPrivacy;
use RoosterLMS\Feedback\FeedbackScope;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Admin\Field;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class SurveyWizard {

	public const ACTION = 'wizard';

	public const POST_ACTION = 'rooster_lms_feedback_wizard';

	public const NEW = 'new';

	public const LEVELS = array(
		'chapter'      => FeedbackScope::CHAPTER,
		'course_end'   => FeedbackScope::COURSE_END,
		'module_end'   => FeedbackScope::MODULE_END,
		'category_end' => FeedbackScope::CATEGORY_END,
	);

	public static function url( array $args = array() ): string {
		return AdminModule::page_url( AdminModule::FEEDBACK_FORMS_SLUG, array( 'action' => self::ACTION ) + array_filter( $args, static fn( $v ): bool => '' !== (string) $v && 0 !== $v ) );
	}

	public static function state(): array {
		$choices = array();
		foreach ( array_keys( self::LEVELS ) as $level ) {
			$value             = Request::key( $level );
			$choices[ $level ] = self::NEW === $value || ctype_digit( $value ) ? $value : '';
		}
		return array(
			'category' => self::valid_category( Request::int( 'category' ) ),
			'choices'  => $choices,
			'org'      => max( 0, Request::int( 'org' ) ),
			'privacy'  => FeedbackPrivacy::from_slug( Request::key( 'privacy' ) ) ?? FeedbackPrivacy::CONFIDENTIAL,
		);
	}

	public static function valid_category( int $category_id ): int {
		$category = $category_id > 0 ? Services::category_repo()->get( $category_id ) : null;
		return null !== $category && CategoryTaxonomy::COURSE === $category->taxonomy && $category->is_active() ? $category->id : 0;
	}

	public static function render(): void {
		$state = self::state();
		$asked = Request::key( 'step' );
		$step  = 0 === $state['category'] || 'programme' === $asked ? 1 : ( 'review' === $asked ? 3 : 2 );
		echo wp_kses( self::steps( $step ), Kses::admin() );
		if ( 1 === $step ) {
			self::render_programme( $state );
		} elseif ( 2 === $step ) {
			self::render_questionnaires( $state, '' === $asked );
		} else {
			self::render_review( $state );
		}
	}

	public static function plan( int $category_id, array $choices, int $org_id ): array {
		$name     = self::name( $category_id );
		$surveys  = FeedbackFormsPage::surveys();
		$existing = array();
		foreach ( Services::feedback_repo()->for_categories( array( $category_id ) )[ $category_id ] ?? array() as $form ) {
			if ( $form->is_active() && $form->org_id === $org_id ) {
				$existing[] = $form;
			}
		}
		$modules = array() !== Services::category_repo()->children( CategoryTaxonomy::COURSE, $category_id );
		$out     = array();
		foreach ( self::LEVELS as $level => $scope ) {
			$choice = $choices[ $level ] ?? '';
			$unit   = ctype_digit( $choice ) ? (int) $choice : 0;
			$skip   = '';
			if ( '' === $choice || ( $unit > 0 && ! isset( $surveys[ $unit ] ) ) ) {
				$skip = 'none';
			} elseif ( FeedbackScope::MODULE_END === $scope && ! $modules ) {
				$skip = 'no_modules';
			} else {
				foreach ( $existing as $form ) {
					if ( $unit > 0 && $form->unit_id === $unit && $form->covers( $scope ) ) {
						$skip = 'asked';
					}
				}
			}
			$out[] = array(
				'level'  => $level,
				'scope'  => $scope,
				'choice' => $choice,
				'unit'   => $unit,
				'title'  => $unit > 0 ? (string) ( $surveys[ $unit ] ?? '' ) : ( self::NEW === $choice ? StarterSurveys::title( $scope, $name ) : '' ),
				'skip'   => $skip,
			);
		}
		return $out;
	}

	public static function apply( int $category_id, array $choices, int $org_id, FeedbackPrivacy $privacy, bool $publish, Actor $actor ): array {
		if ( self::valid_category( $category_id ) !== $category_id || 0 === $category_id ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'category' ) );
		}
		$plan    = self::plan( $category_id, $choices, $org_id );
		$name    = self::name( $category_id );
		$units   = array();
		$created = array();
		$skipped = 0;
		foreach ( $plan as $row ) {
			if ( 'asked' === $row['skip'] ) {
				++$skipped;
			}
			if ( '' !== $row['skip'] ) {
				continue;
			}
			$unit = $row['unit'];
			if ( 0 === $unit ) {
				$unit      = StarterSurveys::create( $row['scope'], $name, $publish, $actor );
				$created[] = $unit;
			}
			$units[ $unit ] = ( $units[ $unit ] ?? 0 ) | $row['scope']->value;
		}
		if ( array() === $units && 0 === $skipped ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'nothing' ) );
		}
		$attached = array();
		foreach ( $units as $unit => $scope ) {
			$attached[] = Services::feedback()->set_form( new FeedbackForm( 0, $unit, $org_id, 0, $scope, $privacy, false, 0, FeedbackForm::ACTIVE, $category_id ), $actor )->id;
		}
		return array(
			'attached' => $attached,
			'created'  => $created,
			'skipped'  => $skipped,
		);
	}

	public static function save(): void {
		AdminPost::verify( self::POST_ACTION, FeedbackFormsPage::CAP );
		$category = Request::posted_int( 'category' );
		$choices  = array();
		foreach ( array_keys( self::LEVELS ) as $level ) {
			$value             = Request::posted_key( $level );
			$choices[ $level ] = self::NEW === $value || ctype_digit( $value ) ? $value : '';
		}
		$org     = max( 0, Request::posted_int( 'org' ) );
		$privacy = FeedbackPrivacy::from_slug( Request::posted_key( 'privacy' ) ) ?? FeedbackPrivacy::CONFIDENTIAL;
		$publish = Request::posted_flag( 'publish' );
		$done    = null;
		$result  = AdminPost::attempt(
			static function () use ( $category, $choices, $org, $privacy, $publish, &$done ): string {
				$done = self::apply( $category, $choices, $org, $privacy, $publish, AdminPost::actor() );
				return 'feedback_wizard_done';
			},
			array(
				'category' => 'feedback_category_invalid',
				'nothing'  => 'feedback_wizard_nothing',
				'scope'    => 'feedback_scope_invalid',
			)
		);
		if ( null === $done ) {
			$again = array(
				'category' => $category,
				'org'      => $org,
				'privacy'  => $privacy->slug(),
				'step'     => 'questionnaires',
			);
			AdminPost::redirect( self::url( $again + $choices ), $result[0], $result[1] );
			return;
		}
		$counts = array( count( $done['attached'] ), count( $done['created'] ), $done['skipped'] );
		$back   = FeedbackFormsPage::return_category_url( $category );
		AdminPost::redirect( '' !== $back ? $back : FeedbackFormsPage::list_url(), 'feedback_wizard_done', $counts );
	}

	private static function steps( int $current ): string {
		$labels = array(
			1 => __( 'Programme', 'rooster-lms' ),
			2 => __( 'Questionnaires', 'rooster-lms' ),
			3 => __( 'Review', 'rooster-lms' ),
		);
		$items  = '';
		foreach ( $labels as $n => $label ) {
			$items .= '<li' . ( $n === $current ? ' aria-current="step" class="is-current"' : '' ) . '><strong>' . esc_html( number_format_i18n( $n ) ) . '</strong> ' . esc_html( $label ) . '</li>';
		}
		return '<ol class="rooster-lms-wizard-steps" aria-label="' . esc_attr__( 'Steps of the wizard', 'rooster-lms' ) . '">' . $items . '</ol>';
	}

	private static function render_programme( array $state ): void {
		$tree  = Services::category_repo()->tree( CategoryTaxonomy::COURSE );
		$names = self::names( array_map( static fn( $c ): int => (int) $c->id, $tree ) );
		$opts  = '<option value="">' . esc_html__( 'Choose a course category…', 'rooster-lms' ) . '</option>';
		foreach ( $tree as $c ) {
			$opts .= '<option value="' . esc_attr( (string) $c->id ) . '"' . selected( $state['category'], $c->id, false ) . '>' . esc_html( str_repeat( '— ', max( 0, $c->depth ) ) . ( $names[ $c->id ] ?? '#' . $c->id ) ) . '</option>';
		}
		echo '<form method="get" action="' . esc_url( admin_url( 'edit.php' ) ) . '">' . wp_kses( AdminPost::hidden_get( AdminModule::FEEDBACK_FORMS_SLUG, array( 'action' => self::ACTION ) ), Kses::admin() );
		Card::open( FeedbackFormsPage::PAGE, 'wizard', array( 'pin' => false ) );
		echo wp_kses(
			Card::rows_html(
				array(
					Field::row(
						__( 'Programme', 'rooster-lms' ),
						'<select id="rooster-lms-wizard-category" name="category" required aria-describedby="rooster-lms-wizard-category-help">' . $opts . '</select>',
						__( 'The course category of the programme. Its subcategories are its modules, and their courses are the chapters of each module. Choose a module itself to set up surveys for that module only.', 'rooster-lms' ),
						array( 'for' => 'rooster-lms-wizard-category' )
					),
				)
			),
			Kses::admin()
		);
		Card::footer();
		echo wp_kses( Ui::button( __( 'Next', 'rooster-lms' ), 'primary', array( 'type' => 'submit' ) ), Kses::admin() );
		Card::close();
		echo '</form>';
	}

	private static function render_questionnaires( array $state, bool $first ): void {
		$category = $state['category'];
		$surveys  = FeedbackFormsPage::surveys();
		$modules  = Services::category_repo()->children( CategoryTaxonomy::COURSE, $category );
		$mnames   = self::names( array_map( static fn( $c ): int => (int) $c->id, $modules ) );
		$asked    = self::asked( $category, $state['org'], $surveys );
		$can_new  = FeedbackFormsPage::can_create_survey();
		$change   = array(
			'href' => self::url(
				array(
					'category' => $category,
					'step'     => 'programme',
				)
			),
			'size' => 'sm',
		);
		$rows     = array(
			Field::row( __( 'Programme', 'rooster-lms' ), '<strong>' . esc_html( self::name( $category ) ) . '</strong> ' . Ui::button( __( 'Change', 'rooster-lms' ), 'ghost', $change ) . ( array() === $modules ? '' : '<br /><span class="description">' . esc_html( sprintf( /* translators: %s: names of the subcategories. */ __( 'Modules: %s', 'rooster-lms' ), implode( ', ', array_values( $mnames ) ) ) ) . '</span>' ), '', array( 'id' => 'rooster-lms-wizard-programme-row' ) ),
		);
		$helps    = array(
			'chapter'      => __( 'At the end of each chapter (section) of every course of the programme, once its lessons are done.', 'rooster-lms' ),
			'course_end'   => __( 'At the end of every course of the programme, once the learner completes it.', 'rooster-lms' ),
			'module_end'   => array() === $modules ? __( 'This category has no subcategories (modules): nothing to ask here.', 'rooster-lms' ) : __( 'Once a learner has completed every course of a module (with its last lesson), once per module.', 'rooster-lms' ),
			'category_end' => __( 'Once a learner has completed every course of the programme (with the last lesson of the last course of the last module).', 'rooster-lms' ),
		);
		$labels   = array(
			'chapter'      => __( 'After each chapter', 'rooster-lms' ),
			'course_end'   => __( 'After each course', 'rooster-lms' ),
			'module_end'   => __( 'After each module', 'rooster-lms' ),
			'category_end' => __( 'After the whole programme', 'rooster-lms' ),
		);
		foreach ( self::LEVELS as $level => $scope ) {
			$current = $state['choices'][ $level ];
			if ( $first && $can_new && 'chapter' !== $level && ! isset( $asked[ $level ] ) && ( 'module_end' !== $level || array() !== $modules ) ) {
				$current = self::NEW;
			}
			$opts = '<option value="">' . esc_html__( 'Don\'t ask', 'rooster-lms' ) . '</option>';
			if ( $can_new ) {
				$opts .= '<option value="' . esc_attr( self::NEW ) . '"' . selected( $current, self::NEW, false ) . '>' . esc_html(
					sprintf(
						/* translators: %s: title of the starter questionnaire. */
						__( 'Create a starter questionnaire: “%s”', 'rooster-lms' ),
						StarterSurveys::title( $scope, self::name( $category ) )
					)
				) . '</option>';
			}
			foreach ( $surveys as $unit => $title ) {
				$opts .= '<option value="' . esc_attr( (string) $unit ) . '"' . selected( $current, (string) $unit, false ) . '>' . esc_html( $title ) . '</option>';
			}
			$id     = 'rooster-lms-wizard-' . str_replace( '_', '-', $level );
			$help   = $helps[ $level ] . ( isset( $asked[ $level ] ) ? ' ' . sprintf( /* translators: %s: questionnaires already asked there. */ __( 'Asked here already: %s.', 'rooster-lms' ), implode( ', ', $asked[ $level ] ) ) : '' );
			$off    = 'module_end' === $level && array() === $modules;
			$rows[] = Field::row(
				$labels[ $level ],
				'<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $level ) . '" aria-describedby="' . esc_attr( $id ) . '-help"' . ( $off ? ' disabled' : '' ) . '>' . $opts . '</select>',
				$help,
				array( 'for' => $id )
			);
		}
		$orgs = '<option value="0">' . esc_html__( 'Every organisation', 'rooster-lms' ) . '</option>';
		foreach ( Services::org_repo()->names_page( 0, 500, \RoosterLMS\I18n\Names::display_language() ) as $id => $org_name ) {
			$orgs .= '<option value="' . esc_attr( (string) $id ) . '"' . selected( $state['org'], $id, false ) . '>' . esc_html( $org_name ) . '</option>';
		}
		$rows[] = Field::row(
			__( 'Who answers', 'rooster-lms' ),
			'<select id="rooster-lms-wizard-org" name="org" aria-describedby="rooster-lms-wizard-org-help">' . $orgs . '</select>',
			__( 'Every organisation, or the learners of one organisation only.', 'rooster-lms' ),
			array( 'for' => 'rooster-lms-wizard-org' )
		);
		$radios = '';
		foreach ( FeedbackPrivacy::cases() as $p ) {
			$radios .= Ui::check( '<input type="radio" name="privacy" value="' . esc_attr( $p->slug() ) . '"' . checked( $state['privacy'] === $p, true, false ) . ' />', esc_html( $p->label() ) ) . ( Ui::kit_markup() ? '' : '<br />' );
		}
		$rows[] = Field::row(
			__( 'Privacy', 'rooster-lms' ),
			Ui::checks( $radios ),
			__( 'Confidential: managers see combined results only, comments without names. Attributed: managers see who answered what.', 'rooster-lms' ),
			array( 'id' => 'rooster-lms-wizard-privacy-row' )
		);
		echo '<form method="get" action="' . esc_url( admin_url( 'edit.php' ) ) . '">' . wp_kses(
			AdminPost::hidden_get(
				AdminModule::FEEDBACK_FORMS_SLUG,
				array(
					'action'   => self::ACTION,
					'category' => $category,
					'step'     => 'review',
				)
			),
			Kses::admin()
		);
		Card::open( FeedbackFormsPage::PAGE, 'wizard', array( 'pin' => false ) );
		echo wp_kses( Card::rows_html( $rows ), Kses::admin() );
		Card::footer();
		echo wp_kses( Ui::button( __( 'Review', 'rooster-lms' ), 'primary', array( 'type' => 'submit' ) ), Kses::admin() );
		Card::close();
		echo '</form>';
	}

	private static function render_review( array $state ): void {
		$category = $state['category'];
		$name     = self::name( $category );
		$plan     = self::plan( $category, $state['choices'], $state['org'] );
		$items    = '';
		$new      = false;
		$any      = false;
		foreach ( $plan as $row ) {
			if ( 'none' === $row['skip'] ) {
				continue;
			}
			$where = self::where( $row['scope'], $name );
			$title = '“' . $row['title'] . '”';
			$text  = match ( $row['skip'] ) {
				/* translators: 1: questionnaire, 2: where it is asked. */
				'asked' => sprintf( __( '%1$s is asked %2$s already: skipped.', 'rooster-lms' ), $title, $where ),
				'no_modules' => __( 'After each module: the category has no subcategories, so nothing is asked.', 'rooster-lms' ),
				/* translators: 1: questionnaire, 2: where it is asked. */
				default => ( 0 === $row['unit'] ? sprintf( __( 'Create %1$s and ask it %2$s.', 'rooster-lms' ), $title, $where ) : sprintf( __( 'Ask %1$s %2$s.', 'rooster-lms' ), $title, $where ) ),
			};
			$new    = $new || ( '' === $row['skip'] && 0 === $row['unit'] );
			$any    = $any || '' === $row['skip'];
			$items .= '<li data-level="' . esc_attr( $row['level'] ) . '" data-skip="' . esc_attr( $row['skip'] ) . '">' . esc_html( $text ) . '</li>';
		}
		$back  = self::url(
			array(
				'category' => $category,
				'org'      => $state['org'],
				'privacy'  => $state['privacy']->slug(),
				'step'     => 'questionnaires',
			) + $state['choices']
		);
		$extra = array(
			'category' => $category,
			'org'      => $state['org'],
			'privacy'  => $state['privacy']->slug(),
		) + array_filter( $state['choices'] );
		echo wp_kses( AdminPost::form( self::POST_ACTION, 0, $extra, 'rooster-lms-survey-wizard' ), Kses::admin() );
		Card::open( FeedbackFormsPage::PAGE, 'wizard', array( 'pin' => false ) );
		$who  = 0 === $state['org'] ? __( 'Every organisation', 'rooster-lms' ) : (string) ( Services::org_repo()->names( array( $state['org'] ), \RoosterLMS\I18n\Names::display_language() )[ $state['org'] ] ?? '#' . $state['org'] );
		$body = '' === $items
			? '<p>' . esc_html__( 'Nothing is chosen: go back and choose a questionnaire for at least one level.', 'rooster-lms' ) . '</p>'
			: '<ul class="rooster-lms-wizard-plan">' . $items . '</ul><p class="description">' . esc_html(
				sprintf(
					/* translators: 1: who answers, 2: privacy. */
					__( 'Who answers: %1$s. Privacy: %2$s.', 'rooster-lms' ),
					$who,
					$state['privacy']->label()
				)
			) . '</p>';
		if ( $new ) {
			$body .= '<p>' . Ui::check( '<input type="checkbox" name="publish" value="1" checked="checked" />', esc_html__( 'Publish the new questionnaires now (otherwise they stay drafts, not asked until you publish them)', 'rooster-lms' ) ) . '</p>';
		}
		echo wp_kses( '<div class="rooster-lms-wizard-review">' . $body . '</div>', Kses::admin() );
		Card::footer();
		echo wp_kses(
			Ui::button( __( 'Back', 'rooster-lms' ), 'outline', array( 'href' => $back ) )
				. ( $any ? ' ' . Ui::button( __( 'Create the surveys', 'rooster-lms' ), 'primary', array( 'type' => 'submit' ) ) : '' ),
			Kses::admin()
		);
		Card::close();
		echo '</form>';
	}

	private static function where( FeedbackScope $scope, string $name ): string {
		return match ( $scope ) {
			/* translators: %s: programme. */
			FeedbackScope::CHAPTER => sprintf( __( 'after each chapter of every course of %s', 'rooster-lms' ), $name ),
			/* translators: %s: programme. */
			FeedbackScope::COURSE_END => sprintf( __( 'after each course of %s', 'rooster-lms' ), $name ),
			/* translators: %s: programme. */
			FeedbackScope::MODULE_END => sprintf( __( 'after each module of %s', 'rooster-lms' ), $name ),
			/* translators: %s: programme. */
			FeedbackScope::CATEGORY_END => sprintf( __( 'once a learner has completed the whole of %s', 'rooster-lms' ), $name ),
		};
	}

	private static function asked( int $category_id, int $org_id, array $surveys ): array {
		$out = array();
		foreach ( Services::feedback_repo()->for_categories( array( $category_id ) )[ $category_id ] ?? array() as $form ) {
			if ( ! $form->is_active() || $form->org_id !== $org_id ) {
				continue;
			}
			foreach ( self::LEVELS as $level => $scope ) {
				if ( $form->covers( $scope ) ) {
					$out[ $level ][] = '“' . ( $surveys[ $form->unit_id ] ?? '#' . $form->unit_id ) . '”';
				}
			}
		}
		return $out;
	}

	private static function name( int $category_id ): string {
		return self::names( array( $category_id ) )[ $category_id ] ?? '';
	}

	private static function names( array $ids ): array {
		$out = array();
		if ( array() === $ids ) {
			return $out;
		}
		foreach ( Services::category_resolver()->nodes( $ids, Switcher::current() ) as $id => $node ) {
			$out[ (int) $id ] = (string) $node->name;
		}
		return $out;
	}
}

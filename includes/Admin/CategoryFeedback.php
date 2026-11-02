<?php

namespace RoosterLMS\Admin;

use RoosterLMS\Categories\CategoryTaxonomy;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Domain\Services;
use RoosterLMS\Feedback\FeedbackForm;
use RoosterLMS\Feedback\FeedbackScope;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class CategoryFeedback {

	public const ANCHOR = 'rooster-lms-category-feedback';

	public static function register(): void {
		add_action( CategoryTaxonomy::COURSE->taxonomy() . '_edit_form_fields', array( self::class, 'render' ), 25, 1 );
	}

	public static function render( $term ): void {
		if ( ! $term instanceof \WP_Term || ! current_user_can( FeedbackFormsPage::CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- AdminModule::SETTINGS_CAP.
			return;
		}
		$category = Services::category_repo()->for_term( (int) $term->term_id );
		if ( null === $category || ! $category->is_active() || CategoryTaxonomy::COURSE !== $category->taxonomy ) {
			return;
		}
		echo wp_kses( self::html( $category->id ), Kses::admin() );
	}

	public static function html( int $category_id ): string {
		$chain = Services::category_repo()->ancestor_ids_many( array( $category_id ) )[ $category_id ] ?? array( $category_id );
		$forms = Services::feedback_repo()->for_categories( $chain );
		$names = array();
		foreach ( Services::category_resolver()->nodes( $chain, Switcher::current() ) as $id => $node ) {
			$names[ (int) $id ] = (string) $node->name;
		}
		$list = array();
		foreach ( array_reverse( $chain ) as $owner ) {
			foreach ( $forms[ $owner ] ?? array() as $form ) {
				if ( $form->is_active() ) {
					$list[] = $form;
				}
			}
		}
		$units = Services::posts()->titles( ObjectType::UNIT, array_map( static fn( FeedbackForm $f ): int => $f->unit_id, $list ), Names::display_language() );
		$items = '';
		foreach ( $list as $form ) {
			$title = trim( (string) ( $units[ $form->unit_id ]['title'] ?? '' ) );
			$where = self::where( $form );
			$from  = $form->category_id === $category_id ? '' : ' <span class="description">' . esc_html(
				sprintf(
					/* translators: %s: the parent category the form is attached to. */
					__( '(from %s)', 'rooster-lms' ),
					$names[ $form->category_id ] ?? '#' . $form->category_id
				)
			) . '</span>';
			$edit   = AdminModule::page_url(
				AdminModule::FEEDBACK_FORMS_SLUG,
				array(
					'form'                                 => $form->id,
					FeedbackFormsPage::RETURN_CATEGORY_ARG => $category_id,
				)
			);
			$items .= '<li data-form="' . esc_attr( (string) $form->id ) . '"><a href="' . esc_url( $edit ) . '">' . esc_html( '' !== $title ? $title : __( '(no title)', 'rooster-lms' ) ) . '</a>' . $from . ' — ' . esc_html( $where ) . '</li>';
		}
		$body  = '' === $items
			? '<p>' . esc_html__( 'No questionnaire is asked in this category yet.', 'rooster-lms' ) . '</p>'
			: '<ul class="rooster-lms-category-feedback__list">' . $items . '</ul>';
		$body .= '<p class="rooster-lms-category-feedback__actions">' . Ui::button(
			__( 'Set up with the wizard', 'rooster-lms' ),
			'primary',
			array(
				'href' => SurveyWizard::url( array( 'category' => $category_id ) ),
				'size' => 'sm',
			)
		) . ' ' . Ui::button(
			__( 'Attach a questionnaire', 'rooster-lms' ),
			'secondary',
			array(
				'href' => FeedbackFormsPage::attach_url(
					array(
						'category' => $category_id,
						FeedbackFormsPage::RETURN_CATEGORY_ARG => $category_id,
					)
				),
				'size' => 'sm',
			)
		);
		if ( FeedbackFormsPage::can_create_survey() ) {
			$body .= ' ' . Ui::button(
				__( 'New questionnaire', 'rooster-lms' ),
				'outline',
				array(
					'href' => FeedbackFormsPage::new_survey_url(),
					'size' => 'sm',
				)
			);
		}
		$body .= '</p><p class="description">' . esc_html__( 'Satisfaction questionnaires of this category\'s courses: at the end of each chapter or course, at the end of each subcategory (a module) and when a learner has completed every course of the category (the programme). Learners answer them on the course pages; the results are in Feedback report.', 'rooster-lms' ) . '</p>';
		return '<tr class="form-field rooster-lms-term-field-feedback" id="' . self::ANCHOR . '"><th scope="row">' . esc_html__( 'Satisfaction surveys', 'rooster-lms' ) . '</th><td><div class="rooster-lms rooster-lms-category-feedback">' . $body . '</div></td></tr>';
	}

	private static function where( FeedbackForm $form ): string {
		$labels = array();
		foreach ( FeedbackScope::cases() as $scope ) {
			if ( $form->covers( $scope ) ) {
				$labels[] = $scope->label();
			}
		}
		return implode( '; ', $labels );
	}
}

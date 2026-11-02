<?php

namespace RoosterLMS\Admin\Questions;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\CategoryTreePage;
use RoosterLMS\Admin\Home\Icons;
use RoosterLMS\Admin\MA\BanksPage;
use RoosterLMS\Admin\Request;
use RoosterLMS\Assessment\QuestionType;
use RoosterLMS\Assessment\QuizMode;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Assets;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\TreeTable;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class QuestionsPage {

	public const TAB = 'questions';

	public const HANDLE = 'rooster-lms-questions';

	public const ENTRY = 'questions';

	public const BOOT_GLOBAL = 'roosterLmsQuestions';

	public const VIEWS = array( 'list', 'table' );

	public const DEPS = array( 'react', 'react-dom', 'wp-element', 'wp-api-fetch', 'wp-i18n', 'wp-a11y', 'wp-hooks', 'wp-dom-ready', 'wp-url' );

	private static array $data = array();

	public static function unit(): int {
		return Request::int( 'quiz' );
	}

	public static function data( QuestionStore $store ): array {
		$unit = $store->unit->id;
		if ( ! isset( self::$data[ $unit ] ) ) {
			$parts               = QuestionsController::parts( $store );
			self::$data[ $unit ] = array(
				'parts'   => $parts,
				'payload' => QuestionsController::index_payload( $store, true, $parts ),
				'rows'    => QuestionRows::rows( $store, $parts['questions'], $parts['categories'], $parts['mirrored'], $parts['drawers'] ),
			);
		}
		return self::$data[ $unit ];
	}

	public static function forget(): void {
		self::$data = array();
	}

	public static function is_current(): bool {
		return is_admin() && BanksPage::SLUG === (string) ( $GLOBALS['plugin_page'] ?? '' ) && self::TAB === Request::key( 'tab' );
	}

	public static function store(): ?QuestionStore {
		$unit = self::unit();
		if ( $unit <= 0 ) {
			return null;
		}
		try {
			return QuestionStore::open( $unit, Actor::admin( get_current_user_id() ) );
		} catch ( DomainError $e ) {
			return null;
		}
	}

	public static function page_opts( ?QuestionStore $store ): array {
		$opts = array(
			'entry' => 't_question_banks_questions',
			'class' => 'rooster-lms-qd-page',
		);
		if ( null === $store ) {
			return $opts;
		}
		$quiz  = self::data( $store )['payload']['quiz'];
		$count = (int) $quiz['questions'];
		$mode  = QuizMode::tryFrom( $store->unit->quiz_mode ) ?? QuizMode::GRADED;
		/* translators: %s: number of questions. */
		$desc = sprintf( _n( '%s question', '%s questions', $count, 'rooster-lms' ), Format::number( $count ) );
		if ( $store->is_bank() ) {
			/* translators: %s: number of quizzes drawing from the bank. */
			$desc .= ' · ' . sprintf( _n( '%s quiz draws from it', '%s quizzes draw from it', (int) $quiz['drawers'], 'rooster-lms' ), Format::number( (int) $quiz['drawers'] ) );
		}
		$actions = Ui::button(
			__( 'Add question', 'rooster-lms' ),
			'primary',
			array(
				'type'           => 'button',
				'size'           => 'sm',
				'data-rl-qd-add' => '1',
				'aria-haspopup'  => 'menu',
				'aria-expanded'  => 'false',
			)
		) . Ui::button(
			__( 'Block editor', 'rooster-lms' ),
			'outline',
			array(
				'href' => (string) get_edit_post_link( $store->post_id, 'raw' ),
				'size' => 'sm',
			)
		);
		$place   = QuestionRows::place_line( $store );
		return $opts + array(
			'aside'   => $place,
			'record'  => html_entity_decode( (string) get_the_title( $store->post_id ), ENT_QUOTES, 'UTF-8' ),
			'meta'    => \RoosterLMS\Admin\Quizzes\QuizList::mode_html( $mode ),
			'desc'    => $desc,
			'actions' => $actions,
			'board'   => false,
		);
	}

	public function render( ?QuestionStore $store ): void {
		if ( null === $store ) {
			$this->render_picker();
			return;
		}
		$data       = self::data( $store );
		$boot       = $data['payload'];
		$targets    = $boot['targets'];
		$categories = $data['parts']['categories'];
		$view       = self::view();
		echo '<div class="rooster-lms rooster-lms-qd is-view-' . esc_attr( $view ) . '" data-rl-qd="' . esc_attr( (string) wp_json_encode( self::config( $store ) ) ) . '">';
		echo '<div class="rooster-lms-qd__main">';
		Card::open(
			BanksPage::PAGE,
			'questions',
			array(
				'flush'   => true,
				'actions' => self::view_switch_html( $view ),
			)
		);
		if ( array() !== $boot['quiz']['translations'] ) {
			$links = array();
			foreach ( $boot['quiz']['translations'] as $t ) {
				$links[] = '' !== $t['edit'] ? '<a href="' . esc_url( $t['edit'] ) . '">' . esc_html( $t['name'] ) . '</a>' : esc_html( $t['name'] );
			}
			echo wp_kses( '<p class="rooster-lms-qd__note description">' . esc_html__( 'This designer edits the questions in the default language. Translations are edited in the block editor of each language:', 'rooster-lms' ) . ' ' . implode( ', ', $links ) . '</p>', Kses::admin() );
		}
		echo '<div class="rooster-lms-qd__list" data-rl-qd-list="1" data-rl-qd-part="list"' . ( 'list' === $view ? '' : ' hidden' ) . '></div>';
		echo '<div class="rooster-lms-qd__table" data-rl-qd-part="table"' . ( 'table' === $view ? '' : ' hidden' ) . '>';
		if ( 0 === count( $boot['questions'] ) ) {
			Card::empty_state(
				__( 'No questions yet', 'rooster-lms' ),
				__( 'Add the first question: choose its type, then write it in the editor beside the table.', 'rooster-lms' ),
				Ui::button(
					__( 'Add question', 'rooster-lms' ),
					'primary',
					array(
						'type'           => 'button',
						'data-rl-qd-add' => '1',
						'aria-haspopup'  => 'menu',
						'aria-expanded'  => 'false',
					)
				)
			);
		}
		echo wp_kses( self::type_filter_html( $boot['questions'] ), Kses::admin() );
		echo wp_kses( self::tree_html( $store, $data['rows'] ), Kses::admin() );
		TreeTable::print_scripts();
		echo '</div>';
		Card::close();
		echo '</div><aside class="rooster-lms-qd__side" data-rl-qd-part="table"' . ( 'table' === $view ? '' : ' hidden' ) . '>';
		Card::open( BanksPage::PAGE, 'editor', array( 'class' => 'rooster-lms-qd__editor-card' ) );
		echo '<div class="rl-qd-editor" data-rl-qd-editor>';
		echo wp_kses( Card::empty_state_html( __( 'Nothing open', 'rooster-lms' ), __( 'Choose a question in the table (Enter opens it), or add one.', 'rooster-lms' ) ), Kses::admin() );
		echo '</div>';
		Card::close();
		Card::open( BanksPage::PAGE, 'quizzes' );
		echo wp_kses( self::targets_html( $targets ), Kses::admin() );
		Card::close();
		echo '</aside>';
		echo wp_kses( self::dialogs_html( $targets, $categories, $store->is_survey() ? null : $data['parts']['skills'] ) . self::type_menu_html( $store->is_survey() ), Kses::admin() );
		echo '</div>';
	}

	public static function view(): string {
		$view = \RoosterLMS\Admin\Home\Prefs::get( get_current_user_id(), \RoosterLMS\Admin\Home\Prefs::QUESTIONS_VIEW, 'list' );
		return is_string( $view ) && in_array( $view, self::VIEWS, true ) ? $view : 'list';
	}

	private static function view_switch_html( string $view ): string {
		$labels = array(
			'list'  => __( 'List', 'rooster-lms' ),
			'table' => __( 'Table', 'rooster-lms' ),
		);
		$html   = '<div class="rl-qd-view" role="group" aria-label="' . esc_attr__( 'Show the questions as', 'rooster-lms' ) . '">';
		foreach ( $labels as $key => $label ) {
			$html .= '<button type="button" class="rl-qd-view__btn" data-rl-qd-view="' . esc_attr( $key ) . '" aria-pressed="' . ( $key === $view ? 'true' : 'false' ) . '">' . esc_html( $label ) . '</button>';
		}
		return $html . '</div>';
	}

	private static function tree_html( QuestionStore $store, array $rows ): string {
		$bulk = Ui::button(
			__( 'Set category…', 'rooster-lms' ),
			'outline',
			array(
				'size'            => 'sm',
				'data-rl-qd-bulk' => 'category',
			)
		)
			. Ui::button(
				__( 'Set points…', 'rooster-lms' ),
				'outline',
				array(
					'size'            => 'sm',
					'data-rl-qd-bulk' => 'points',
				)
			)
			. ( $store->is_survey() ? '' : Ui::button(
				__( 'Set difficulty…', 'rooster-lms' ),
				'outline',
				array(
					'size'            => 'sm',
					'data-rl-qd-bulk' => 'difficulty',
				)
			) . Ui::button(
				__( 'Set skill…', 'rooster-lms' ),
				'outline',
				array(
					'size'            => 'sm',
					'data-rl-qd-bulk' => 'skill',
				)
			) )
			. Ui::button(
				__( 'Copy to quiz…', 'rooster-lms' ),
				'outline',
				array(
					'size'            => 'sm',
					'data-rl-qd-bulk' => 'copy',
				)
			)
			. Ui::button(
				__( 'Delete', 'rooster-lms' ),
				'destructive',
				array(
					'size'            => 'sm',
					'data-rl-qd-bulk' => 'delete',
				)
			);
		return TreeTable::render(
			array(
				'id'         => 'rooster-lms-questions-tree',
				'caption'    => __( 'Questions by category', 'rooster-lms' ),
				'columns'    => QuestionRows::columns( $store->is_bank() ),
				'rows'       => $rows,
				'kinds'      => array(
					'qcat' => array(
						/* translators: %s: number of questions. */
						'count' => array( _n( '%s question', '%s questions', 1, 'rooster-lms' ), _n( '%s question', '%s questions', 2, 'rooster-lms' ) ),
					),
				),
				'rules'      => array(
					'qcat'     => array( 'parents' => array( '' ) ),
					'question' => array(
						'parents' => array( 'qcat' ),
						'across'  => true,
					),
				),
				'select'     => true,
				'bulk'       => $bulk,
				'count_kind' => 'question',
				'sort'       => array(
					'mode'  => 'client',
					'kinds' => array( 'question' ),
				),
				'search'     => __( 'Search these questions…', 'rooster-lms' ),
				'class'      => 'rooster-lms-qd__tree',
				'l10n'       => array(
					/* translators: %s: number of questions. */
					'countOne'  => _n( '%s question', '%s questions', 1, 'rooster-lms' ),
					/* translators: %s: number of questions. */
					'countMany' => _n( '%s question', '%s questions', 2, 'rooster-lms' ),
					/* translators: 1: questions shown, 2: questions in all. */
					'countSome' => __( '%1$s of %2$s questions', 'rooster-lms' ),
					'empty'     => __( 'No questions yet.', 'rooster-lms' ),
					/* translators: %s: row title. */
					'grip'      => __( 'Move %s: drag to another place or category, or press Alt with the up or down arrow', 'rooster-lms' ),
				),
			)
		);
	}

	private static function type_filter_html( array $questions ): string {
		$counts = array();
		foreach ( $questions as $q ) {
			$counts[ (string) $q['type'] ] = ( $counts[ (string) $q['type'] ] ?? 0 ) + 1;
		}
		if ( count( $counts ) < 2 ) {
			return '';
		}
		$options = '<option value="">' . esc_html__( 'Every type', 'rooster-lms' ) . '</option>';
		foreach ( QuestionType::cases() as $type ) {
			if ( isset( $counts[ $type->slug() ] ) ) {
				$options .= '<option value="' . esc_attr( $type->slug() ) . '">' . esc_html(
					sprintf(
						/* translators: 1: question type, 2: number of questions of that type. */
						__( '%1$s: %2$s', 'rooster-lms' ),
						$type->label(),
						Format::number( $counts[ $type->slug() ] )
					)
				) . '</option>';
			}
		}
		$select = '<select class="' . esc_attr( Ui::select_class() ) . '" id="rooster-lms-qd-type-filter" data-rl-qd-type-filter data-rl-native>' . $options . '</select>';
		if ( Ui::kit_markup() ) {
			return '<div class="' . esc_attr( Ui::filters_class( 'rooster-lms-qd__type-filter' ) ) . '">' . Ui::filter_start( __( 'Type', 'rooster-lms' ), 'rooster-lms-qd-type-filter' ) . $select . Ui::filter_end() . '</div>';
		}
		return '<p class="rooster-lms-field rooster-lms-qd__type-filter"><label class="rooster-lms-field__label" for="rooster-lms-qd-type-filter">' . esc_html__( 'Type', 'rooster-lms' ) . '</label>' . $select . '</p>';
	}

	private static function targets_html( array $targets ): string {
		$html = '<p class="description" id="rooster-lms-qd-targets-help">' . esc_html__( 'Drag a question onto a quiz or bank to copy it there. Its ⋯ menu copies or moves it too.', 'rooster-lms' ) . '</p>';
		if ( array() === $targets ) {
			return $html . wp_kses( Card::empty_state_html( __( 'No other quiz', 'rooster-lms' ), __( 'There is no other quiz or bank you may edit.', 'rooster-lms' ) ), Kses::admin() );
		}
		$html .= Ui::kit_fields( Ui::field( __( 'Find a quiz', 'rooster-lms' ), '<input class="' . esc_attr( Ui::input_class() ) . '" type="search" id="rooster-lms-qd-targets-search" data-rl-qd-targets-search autocomplete="off" />', array( 'for' => 'rooster-lms-qd-targets-search' ) ) );
		$html .= '<ul class="rooster-lms-qd__targets" data-rl-qd-targets aria-describedby="rooster-lms-qd-targets-help">';
		foreach ( $targets as $t ) {
			$html .= self::target_item( $t );
		}
		$html .= '</ul><p class="rooster-lms-muted" data-rl-qd-targets-empty hidden>' . esc_html__( 'Nothing matches this search.', 'rooster-lms' ) . '</p>';
		return $html;
	}

	public static function target_item( array $t ): string {
		$mode = QuizMode::from_slug( $t['mode'] ) ?? QuizMode::GRADED;
		return '<li class="rooster-lms-qd__target" data-rl-qd-target data-unit="' . esc_attr( (string) $t['unit'] ) . '" data-title="' . esc_attr( $t['title'] ) . '">'
			. '<button type="button" class="rooster-lms-qd__target-button" data-rl-qd-target-pick>' . esc_html( $t['title'] ) . '</button>'
			. \RoosterLMS\Admin\Quizzes\QuizList::mode_html( $mode )
			. '<span class="rooster-lms-qd__target-state" data-rl-qd-target-state aria-hidden="true"></span>'
			. '<a class="rooster-lms-qd__target-open" href="' . esc_url( $t['url'] ) . '" ' . ( Ui::kit_markup() ? 'data-ra-tip' : 'data-rl-tip' ) . '="' . esc_attr__( 'Open its questions', 'rooster-lms' ) . '" aria-label="' . esc_attr(
				/* translators: %s: quiz title. */
				sprintf( __( 'Open the questions of “%s”', 'rooster-lms' ), $t['title'] )
			) . '">' . Icons::svg( 'external-link', 14 ) . '</a></li>';
	}

	private static function dialogs_html( array $targets, array $categories, ?array $skills = null ): string {
		$options = '<option value="0">' . esc_html__( '— Choose a quiz —', 'rooster-lms' ) . '</option>';
		foreach ( $targets as $t ) {
			$options .= '<option value="' . esc_attr( (string) $t['unit'] ) . '">' . esc_html( $t['title'] ) . ( $t['bank'] ? ' · ' . esc_html__( 'Bank', 'rooster-lms' ) : '' ) . '</option>';
		}
		$html = Ui::dialog(
			'rooster-lms-qd-pick',
			__( 'Copy to a quiz', 'rooster-lms' ),
			'<p data-rl-qd-pick-text></p>' . Ui::kit_fields( Ui::field( __( 'Quiz or bank', 'rooster-lms' ), '<select class="' . esc_attr( Ui::select_class() ) . '" id="rooster-lms-qd-pick-quiz" data-rl-qd-pick-quiz>' . $options . '</select>', array( 'for' => 'rooster-lms-qd-pick-quiz' ) ) )
				. ( Ui::kit_markup() ? '<p>' : '<p class="rooster-lms-field rooster-lms-field--check">' ) . ( \RoosterLMS\UI\Ui::kit_toggle( '', false, array( 'id' => 'rooster-lms-qd-pick-move', 'label' => __( 'Move it there (remove it from this quiz)', 'rooster-lms' ), 'attrs' => array( 'data-rl-qd-pick-move' => '' ) ) )
					?? '<label class="rooster-lms-toggle"><input class="rooster-lms-toggle__input" type="checkbox" role="switch" data-rl-qd-pick-move /> <span class="rooster-lms-toggle__label">' . esc_html__( 'Move it there (remove it from this quiz)', 'rooster-lms' ) . '</span></label>' ) . '</p>'
				. '<p class="description">' . esc_html__( 'The copy goes to the end of that quiz, with new identifiers; earlier answers stay with the original.', 'rooster-lms' ) . '</p>',
			__( 'Copy', 'rooster-lms' )
		);
		$cats = '<option value="0">' . esc_html__( 'No category', 'rooster-lms' ) . '</option>';
		foreach ( $categories as $c ) {
			if ( 1 === (int) $c['state'] ) {
				$cats .= '<option value="' . esc_attr( (string) $c['id'] ) . '">' . esc_html( (string) $c['name'] ) . '</option>';
			}
		}
		$html .= Ui::dialog(
			'rooster-lms-qd-category',
			__( 'Set the category', 'rooster-lms' ),
			'<p data-rl-qd-category-text></p>' . Ui::kit_fields( Ui::field( __( 'Category', 'rooster-lms' ), '<select class="' . esc_attr( Ui::select_class() ) . '" id="rooster-lms-qd-category-select" data-rl-qd-category-select>' . $cats . '</select>', array( 'for' => 'rooster-lms-qd-category-select' ) ) ),
			__( 'Set', 'rooster-lms' )
		);
		$html .= Ui::dialog(
			'rooster-lms-qd-points',
			__( 'Set the points', 'rooster-lms' ),
			'<p data-rl-qd-points-text></p>' . Ui::kit_fields( Ui::field( __( 'Points (0–100)', 'rooster-lms' ), '<input class="' . esc_attr( Ui::input_class( 'rooster-lms-input', array( 'short' => true ) ) ) . '" type="number" min="0" max="100" step="0.5" value="1" id="rooster-lms-qd-points-input" data-rl-qd-points-input />', array( 'for' => 'rooster-lms-qd-points-input' ) ) ),
			__( 'Set', 'rooster-lms' )
		);
		if ( null !== $skills ) {
			$html .= self::metadata_dialogs_html( $skills );
		}
		$html .= Ui::dialog(
			'rooster-lms-qd-delete',
			__( 'Delete these questions?', 'rooster-lms' ),
			'<p data-rl-qd-delete-text></p><p>' . esc_html__( 'A question learners answered is archived, not erased: past attempts keep it with their answers, scores and results; new attempts will not show it. Undo is offered right after.', 'rooster-lms' ) . '</p>',
			__( 'Delete', 'rooster-lms' ),
			'destructive'
		);
		return $html;
	}

	private static function metadata_dialogs_html( array $skills ): string {
		$levels = '<option value="0">' . esc_html__( 'Not set', 'rooster-lms' ) . '</option>';
		foreach ( array( 1, 2, 3, 4, 5 ) as $n ) {
			$levels .= '<option value="' . esc_attr( (string) $n ) . '">' . esc_html( Format::number( $n ) . ' · ' . QuestionRows::difficulty_label( $n ) ) . '</option>';
		}
		$html  = Ui::dialog(
			'rooster-lms-qd-difficulty',
			__( 'Set the difficulty', 'rooster-lms' ),
			'<p data-rl-qd-meta-text></p>' . Ui::kit_fields( Ui::field( __( 'Difficulty', 'rooster-lms' ), '<select class="' . esc_attr( Ui::select_class() ) . '" id="rooster-lms-qd-difficulty-select" data-rl-qd-meta-select>' . $levels . '</select>', array( 'for' => 'rooster-lms-qd-difficulty-select' ) ) )
				. '<p class="description">' . esc_html__( 'A variant keeps the difficulty of the first question of its family.', 'rooster-lms' ) . '</p>',
			__( 'Set', 'rooster-lms' )
		);
		$names = '<option value="0">' . esc_html__( 'The skill of each question’s category', 'rooster-lms' ) . '</option>';
		foreach ( $skills as $skill ) {
			$names .= '<option value="' . esc_attr( (string) $skill['id'] ) . '">' . esc_html( ( '' !== (string) $skill['path'] ? $skill['path'] . ' › ' : '' ) . $skill['name'] ) . '</option>';
		}
		$html .= Ui::dialog(
			'rooster-lms-qd-skill',
			__( 'Set the skill', 'rooster-lms' ),
			'<p data-rl-qd-meta-text></p>' . Ui::kit_fields( Ui::field( __( 'Skill', 'rooster-lms' ), '<select class="' . esc_attr( Ui::select_class() ) . '" id="rooster-lms-qd-skill-select" data-rl-qd-meta-select>' . $names . '</select>', array( 'for' => 'rooster-lms-qd-skill-select' ) ) ),
			__( 'Set', 'rooster-lms' )
		);
		return $html;
	}

	public static function type_menu_html( bool $survey ): string {
		$html = '<div class="rooster-lms-qd__types" data-rl-qd-types hidden role="menu" aria-label="' . esc_attr__( 'Question type', 'rooster-lms' ) . '">';
		$types = QuestionType::cases();
		usort( $types, static fn( QuestionType $a, QuestionType $b ): int => (int) ( QuestionType::H5P !== $a ) <=> (int) ( QuestionType::H5P !== $b ) );
		foreach ( $types as $type ) {
			if ( $type->survey_only() && ! $survey ) {
				continue;
			}
			$html .= '<button type="button" class="rooster-lms-qd__type" role="menuitem" data-rl-qd-type="' . esc_attr( $type->slug() ) . '">' . QuestionRows::type_badge( $type ) . '<span>' . esc_html( self::type_help( $type ) ) . '</span></button>';
		}
		return $html . '</div>';
	}

	public static function type_help( QuestionType $type ): string {
		return match ( $type ) {
			QuestionType::SINGLE => __( 'One right option', 'rooster-lms' ),
			QuestionType::MULTIPLE => __( 'Several right options', 'rooster-lms' ),
			QuestionType::TRUE_FALSE => __( 'True or false', 'rooster-lms' ),
			QuestionType::GAPS => __( 'Words typed into gaps of the text', 'rooster-lms' ),
			QuestionType::SHORT => __( 'A word or number typed', 'rooster-lms' ),
			QuestionType::ORDER => __( 'Items put in the right order', 'rooster-lms' ),
			QuestionType::MATCH => __( 'Pairs matched', 'rooster-lms' ),
			QuestionType::ESSAY => __( 'Free text, graded by staff', 'rooster-lms' ),
			QuestionType::RATING => __( 'A scale (surveys)', 'rooster-lms' ),
			QuestionType::H5P => __( 'An interactive H5P content, scored by the browser', 'rooster-lms' ),
			QuestionType::HOTSPOT => __( 'The right areas of an image clicked', 'rooster-lms' ),
			QuestionType::LABEL => __( 'Labels put on the areas of an image', 'rooster-lms' ),
			QuestionType::MARK => __( 'The right words of a text marked', 'rooster-lms' ),
		};
	}

	private function render_picker(): void {
		$targets = QuestionRows::targets( 0 );
		$counts  = QuestionRows::counts( array_map( static fn( array $t ): int => $t['unit'], $targets ) );
		Card::open( BanksPage::PAGE, 'questions', array( 'title' => __( 'All quizzes', 'rooster-lms' ) ) );
		if ( self::unit() > 0 ) {
			echo wp_kses( Ui::notice( __( 'That quiz was not found, or you may not edit it.', 'rooster-lms' ), 'warning' ), Kses::admin() );
		}
		if ( array() === $targets ) {
			Card::empty_state(
				__( 'No quizzes yet', 'rooster-lms' ),
				__( 'Create a quiz, then open its questions here.', 'rooster-lms' ),
				Ui::button( __( 'Add new quiz', 'rooster-lms' ), 'primary', array( 'href' => admin_url( 'post-new.php?post_type=' . \RoosterLMS\Content\PostTypes::QUIZ ) ) )
			);
			Card::close();
			return;
		}
		Card::desc( __( 'Choose the quiz or bank whose questions you want to edit.', 'rooster-lms' ) );
		$html = '<ul class="rooster-lms-qd__picker">';
		foreach ( $targets as $t ) {
			$n     = (int) ( $counts[ $t['unit'] ] ?? 0 );
			$mode  = QuizMode::from_slug( $t['mode'] ) ?? QuizMode::GRADED;
			$html .= '<li class="rooster-lms-qd__picker-item"><a class="rooster-lms-qd__picker-link" href="' . esc_url( $t['url'] ) . '">' . esc_html( $t['title'] ) . '</a> ' . \RoosterLMS\Admin\Quizzes\QuizList::mode_html( $mode )
				/* translators: %s: number of questions. */
				. ' <span class="rooster-lms-muted">' . esc_html( sprintf( _n( '%s question', '%s questions', $n, 'rooster-lms' ), Format::number( $n ) ) ) . '</span></li>';
		}
		echo wp_kses( $html . '</ul>', Kses::admin() );
		Card::close();
	}

	private static function config( QuestionStore $store ): array {
		return array(
			'rest'  => esc_url_raw( rest_url( 'rooster-lms/v1/quizzes/' . $store->unit->id . '/questions' ) ),
			'nonce' => wp_create_nonce( 'wp_rest' ),
			'unit'  => $store->unit->id,
			'media' => current_user_can( 'upload_files' ),
		);
	}

	public static function enqueue_styles(): void {
		if ( ! self::is_current() ) {
			return;
		}
		Assets::enqueue_tree_table();
		Assets::enqueue_styles();
		if ( '' !== self::register() ) {
			wp_enqueue_style( self::HANDLE );
		}
		QuestionPreview::enqueue_styles();
	}

	public static function enqueue( $hook_suffix ): void {
		if ( ! is_string( $hook_suffix ) || ! AdminModule::is_page( $hook_suffix, BanksPage::SLUG ) || ! self::is_current() ) {
			return;
		}
		$store = self::store();
		if ( null === $store ) {
			return;
		}
		self::enqueue_styles();
		wp_enqueue_script( Assets::SELECT );
		Assets::enqueue_tip();
		if ( current_user_can( 'upload_files' ) ) {
			wp_enqueue_media();
		}
		if ( '' === self::register() ) {
			return;
		}
		$boot  = self::data( $store )['payload'] + array(
			'api'   => 1,
			'unit'  => $store->unit->id,
			'rest'  => esc_url_raw( rest_url( 'rooster-lms/v1/quizzes/' . $store->unit->id . '/questions' ) ),
			'nonce' => wp_create_nonce( 'wp_rest' ),
			'media' => current_user_can( 'upload_files' ),
			'open'  => \RoosterLMS\Assessment\QuestionParser::uuid( Request::text( 'question', 40 ) ),
			'view'  => self::view(),
			'added' => \RoosterLMS\Assessment\QuestionParser::uuid( Request::text( 'added', 40 ) ),
			'prefs' => '/rooster-lms/v1/admin/ui-prefs',
			'lang'  => array(
				'current'    => \RoosterLMS\I18n\Names::display_language(),
				'default'    => \RoosterLMS\I18n\Names::display_language(),
				'translates' => false,
			),
		);
		$sizes = \RoosterLMS\Admin\Home\Prefs::get( get_current_user_id(), \RoosterLMS\Admin\Home\Prefs::FIELD_SIZES, array() );
		$sizes = is_array( $sizes ) && array() !== $sizes ? $sizes : new \stdClass();
		wp_add_inline_script( self::HANDLE, 'window.roosterLmsFieldSizes = window.roosterLmsFieldSizes || ' . wp_json_encode( $sizes, JSON_HEX_TAG | JSON_HEX_AMP ) . '; window.' . self::BOOT_GLOBAL . ' = ' . wp_json_encode( $boot, JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
		wp_enqueue_script( self::HANDLE );
		if ( function_exists( 'rooster_admin_table_assets' ) ) {
			rooster_admin_table_assets( array( 'twin', 'cards' ) );
		}
	}

	public static function register(): string {
		if ( wp_script_is( self::HANDLE, 'registered' ) ) {
			return self::HANDLE;
		}
		$dir  = CategoryTreePage::build_dir();
		$root = untrailingslashit( wp_normalize_path( ROOSTER_LMS_DIR ) );
		if ( '' === $dir || ! str_starts_with( $dir . '/', $root . '/' ) || ! is_readable( $dir . '/' . self::ENTRY . '.js' ) || ! is_readable( $dir . '/' . self::ENTRY . '.asset.php' ) ) {
			return '';
		}
		$meta    = include $dir . '/' . self::ENTRY . '.asset.php';
		$meta    = is_array( $meta ) ? $meta : array();
		$version = is_string( $meta['version'] ?? null ) ? $meta['version'] : ROOSTER_LMS_VERSION;
		$deps    = array_values( array_unique( array_merge( self::DEPS, array( Assets::TREE_TABLE ), array_filter( (array) ( $meta['dependencies'] ?? array() ), 'is_string' ) ) ) );
		$url     = plugins_url( ltrim( substr( $dir, strlen( $root ) ), '/' ) . '/', ROOSTER_LMS_FILE );
		wp_register_script( self::HANDLE, $url . self::ENTRY . '.js', $deps, $version, array( 'in_footer' => true ) );
		wp_set_script_translations( self::HANDLE, 'rooster-lms', ROOSTER_LMS_DIR . 'languages' );
		if ( is_readable( $dir . '/' . self::ENTRY . '.css' ) ) {
			wp_register_style( self::HANDLE, $url . self::ENTRY . '.css', array( Assets::UI, Assets::TREE_TABLE ), $version );
			wp_style_add_data( self::HANDLE, 'rtl', 'replace' );
		}
		return self::HANDLE;
	}
}

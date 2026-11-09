<?php

namespace RoosterLMS\Admin;

use RoosterLMS\Assessment\QuestionDisplay;
use RoosterLMS\Assessment\QuestionType;
use RoosterLMS\Assessment\QuizVersions;
use RoosterLMS\Content\Unit;
use RoosterLMS\Domain\Services;
use RoosterLMS\Admin\Tables\StaticTable;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Admin\Page;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class VersionsPage {

	public const ACTIONS = array();

	public const PAGE = 'question_versions';

	public function render(): void {
		AdminPost::require_cap( QuizScreens::CAP );
		$unit = QuizScreens::requested();
		if ( null === $unit ) {
			Page::open( self::PAGE, array( 'class' => 'rooster-lms-versions' ) );
			Card::open( self::PAGE, 'quizzes', array( 'flush' => true ) );
			echo wp_kses( QuizScreens::chooser( AdminModule::VERSIONS_SLUG ), Kses::admin() );
			Card::close();
			Page::close();
			return;
		}
		Page::open(
			self::PAGE,
			array(
				'record'  => QuizScreens::title( $unit ),
				'actions' => QuizScreens::edit_action( $unit ),
				'class'   => 'rooster-lms-versions',
			)
		);
		echo wp_kses( QuizScreens::strip_html( $unit, self::PAGE ), Kses::admin() );
		$question_id = Request::int( 'question' );
		if ( $question_id > 0 ) {
			$this->render_question( $unit, $question_id );
		} else {
			$this->render_list( $unit );
		}
		Page::close();
	}

	private static function note(): void {
		Card::footer();
		Card::note( __( 'Fixing the wording of a question, an option or an explanation, or reordering options and questions, never creates a version: reviews of the current version show the corrected wording. Changing the correct answers, the type, the points or the set of options creates a new version, and saving re-aligns the answers given on earlier versions to it (their scores, results and points follow); answers that cannot be mapped and answers staff corrected by hand keep their grades. Reviews show the question exactly as the learner answered it.', 'rooster-lms' ) );
	}

	private function render_list( Unit $unit ): void {
		$questions = Services::quiz_versions()->questions( $unit->id );
		if ( array() === $questions ) {
			Card::open( self::PAGE, 'questions' );
			$post = (int) $unit->home_post_id;
			$edit = $post > 0 && current_user_can( 'edit_post', $post ) ? (string) get_edit_post_link( $post, 'raw' ) : '';
			Card::empty_state(
				__( 'This quiz has no questions yet.', 'rooster-lms' ),
				'',
				'' === $edit ? '' : Ui::button(
					__( 'Edit the quiz', 'rooster-lms' ),
					'primary',
					array(
						'href' => $edit,
						'size' => 'sm',
					)
				)
			);
			self::note();
			Card::close();
			return;
		}
		Card::open( self::PAGE, 'questions', array( 'flush' => true ) );
		$rows   = array();
		$number = 0;
		$texts  = QuizScreens::question_texts( $unit->id );
		foreach ( $questions as $q ) {
			$active = 1 === (int) $q['state'];
			$type   = QuestionType::from_slug( (string) $q['type'] );
			$rows[] = StaticTable::row_of(
				sprintf(
					'<tr data-question="%1$d" data-state="%2$d"><td>%3$s</td><td class="rooster-lms-question-text">%13$s</td><td>%4$s</td><td>%5$s</td><td>%6$s</td><td>%7$s</td><td>%8$s</td><td>%9$s</td><td><a href="%10$s">%11$s</a>%12$s</td></tr>',
					(int) $q['id'],
					(int) $q['state'],
					esc_html( $active ? number_format_i18n( ++$number ) : __( 'Removed', 'rooster-lms' ) ),
					esc_html( null === $type ? (string) $q['type'] : $type->label() ),
					esc_html( 'v' . number_format_i18n( (int) $q['version_no'] ) ),
					esc_html( number_format_i18n( (int) $q['versions'] ) ),
					esc_html( number_format_i18n( (int) $q['reworded'] ) ),
					esc_html( self::earlier( (array) $q['earlier'] ) ),
					esc_html( number_format_i18n( (int) $q['open'] ) ),
					esc_url( AdminModule::page_url( AdminModule::VERSIONS_SLUG, array( 'quiz' => $unit->id, 'question' => (int) $q['id'] ) ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- a compact map.
					esc_html__( 'Versions', 'rooster-lms' ),
					$active && self::needs_regrade( (array) $q['earlier'] )
					? ' | <a href="' . esc_url( QuizVersions::regrade_url( $unit->id, (int) $q['id'] ) ) . '">' . esc_html__( 'Regrade earlier answers', 'rooster-lms' ) . '</a>'
					: '',
					esc_html( $texts[ (int) $q['id'] ] ?? '' )
				),
				array(
					'number'   => $active ? $number : null,
					'question' => $texts[ (int) $q['id'] ] ?? '',
					'versions' => (int) $q['versions'],
					'reworded' => (int) $q['reworded'],
					'open'     => (int) $q['open'],
				)
			);
		}
		DataTable::display(
			new StaticTable(
				'admin.versions',
				array(
					new Column( 'number', '#', true, 'end', false ),
					new Column( 'question', __( 'Question', 'rooster-lms' ), true ),
					new Column( 'type', __( 'Type', 'rooster-lms' ) ),
					new Column( 'current', __( 'Current version', 'rooster-lms' ) ),
					new Column( 'versions', __( 'Versions', 'rooster-lms' ), true, 'end' ),
					new Column( 'reworded', __( 'Wording edits', 'rooster-lms' ), true, 'end' ),
					new Column( 'earlier', __( 'Earlier answers', 'rooster-lms' ) ),
					new Column( 'open', __( 'Attempts in progress', 'rooster-lms' ), true, 'end' ),
					new Column( 'links', __( 'Links', 'rooster-lms' ) ),
				),
				$rows,
				array(
					'class'   => 'rooster-lms-versions-questions',
					'caption' => __( 'Questions', 'rooster-lms' ),
					'cap'     => QuizScreens::CAP,
					'base'    => AdminModule::page_url( AdminModule::VERSIONS_SLUG, array( 'quiz' => $unit->id ) ),
				)
			)
		);
		self::note();
		Card::close();
	}

	private function render_question( Unit $unit, int $question_id ): void {
		$data    = Services::quiz_versions()->versions( $question_id );
		$actions = Ui::button(
			__( 'All questions', 'rooster-lms' ),
			'outline',
			array(
				'href' => AdminModule::page_url( AdminModule::VERSIONS_SLUG, array( 'quiz' => $unit->id ) ),
				'size' => 'sm',
			)
		);
		if ( null === $data || (int) $data['unit_id'] !== $unit->id ) {
			Card::open( self::PAGE, 'question', array( 'actions' => $actions ) );
			echo wp_kses( Ui::notice( __( 'That question does not belong to this quiz.', 'rooster-lms' ), 'destructive' ), Kses::admin() );
			Card::close();
			return;
		}
		$stale = Services::quiz_versions()->stale( $unit->id )[ $question_id ] ?? array();
		if ( self::needs_regrade( $stale ) ) {
			$actions .= Ui::button(
				__( 'Regrade earlier answers', 'rooster-lms' ),
				'outline',
				array(
					'href' => QuizVersions::regrade_url( $unit->id, $question_id ),
					'size' => 'sm',
				)
			);
		}
		$reworded = (int) ( $data['reworded']['count'] ?? 0 );
		Card::open(
			self::PAGE,
			'question',
			array(
				/* translators: %s: version number. */
				'title'   => sprintf( __( 'Question versions (current: v%s)', 'rooster-lms' ), number_format_i18n( (int) $data['current_version_no'] ) ),
				'actions' => $actions,
				'flush'   => $reworded <= 0,
			)
		);
		if ( $reworded > 0 ) {
			echo '<p class="' . ( Ui::kit_markup() ? 'rooster-admin-card__desc' : 'rooster-lms-card__desc' ) . ' rooster-lms-reworded" data-reworded="' . esc_attr( (string) $reworded ) . '">' . esc_html(
				sprintf(
					/* translators: 1: number of wording edits, 2: date and time of the last one. */
					_n( 'The wording of the current version was edited %1$s time (last on %2$s). Reviews of answers on it show the corrected wording.', 'The wording of the current version was edited %1$s times (last on %2$s). Reviews of answers on it show the corrected wording.', $reworded, 'rooster-lms' ),
					number_format_i18n( $reworded ),
					QuizScreens::when( $data['reworded']['last_at'] ?? null )
				)
			) . '</p>';
		}
		$rows  = array();
		$texts = self::texts_in_language( $unit, (string) $data['uuid'], (array) $data['versions'] );
		foreach ( (array) $data['versions'] as $v ) {
			if ( is_array( $v['display'] ?? null ) && isset( $texts[ (int) $v['id'] ] ) ) {
				$v['display'] = self::with_texts( $v['display'], $texts[ (int) $v['id'] ] );
			}
			$current = (int) $v['version_no'] === (int) $data['current_version_no'];
			$type    = QuestionType::from_slug( (string) $v['type'] );
			$points  = (float) $v['points'];
			$rows[]  = StaticTable::row_of(
				sprintf(
					'<tr data-version="%1$d" data-version-no="%2$d"%3$s><td>%4$s</td><td>%5$s</td><td>%6$s</td><td>%7$s</td><td>%8$s</td><td>%9$s</td><td>%10$s</td><td>%11$s</td></tr>',
					(int) $v['id'],
					(int) $v['version_no'],
					$current ? ' class="rooster-lms-current"' : '',
					esc_html( 'v' . number_format_i18n( (int) $v['version_no'] ) . ( $current ? ' ' . __( '(current)', 'rooster-lms' ) : '' ) ),
					esc_html(
						sprintf(
						/* translators: 1: date and time, 2: name of the person who saved the quiz. */
							__( '%1$s by %2$s', 'rooster-lms' ),
							QuizScreens::when( (string) $v['created_at'] ),
							'' !== (string) ( $v['created_by']['name'] ?? '' ) ? (string) $v['created_by']['name'] : __( 'System', 'rooster-lms' )
						)
					),
					esc_html( QuizScreens::changes( (array) $v['changes'] ) ),
					esc_html(
						sprintf(
						/* translators: 1: question type, 2: points. */
							__( '%1$s, %2$s points', 'rooster-lms' ),
							null === $type ? (string) $v['type'] : $type->label(),
							number_format_i18n( $points, floor( $points ) === $points ? 0 : 2 )
						)
					),
					esc_html( number_format_i18n( (int) $v['answers'] ) ),
					esc_html( number_format_i18n( (int) $v['learners'] ) ),
					esc_html( number_format_i18n( (int) $v['open'] ) ),
					self::display_html( is_array( $v['display'] ?? null ) ? $v['display'] : null, (bool) $v['exact'], $type )
				),
				array(
					'version'  => (int) $v['version_no'],
					'answers'  => (int) $v['answers'],
					'learners' => (int) $v['learners'],
				)
			);
		}
		DataTable::display(
			new StaticTable(
				'admin.question-versions',
				array(
					new Column( 'version', __( 'Version', 'rooster-lms' ), true, 'start', false ),
					new Column( 'saved', __( 'Saved', 'rooster-lms' ) ),
					new Column( 'changes', __( 'What changed', 'rooster-lms' ) ),
					new Column( 'type', __( 'Type and points', 'rooster-lms' ) ),
					new Column( 'answers', __( 'Answers', 'rooster-lms' ), true, 'end' ),
					new Column( 'learners', __( 'Learners', 'rooster-lms' ), true, 'end' ),
					new Column( 'open', __( 'Attempts in progress', 'rooster-lms' ), false, 'end' ),
					new Column( 'display', __( 'As the learners saw it', 'rooster-lms' ) ),
				),
				$rows,
				array(
					'class'   => 'rooster-lms-versions-table',
					'caption' => __( 'Question versions', 'rooster-lms' ),
					'cap'     => QuizScreens::CAP,
					'base'    => AdminModule::page_url(
						AdminModule::VERSIONS_SLUG,
						array(
							'quiz'     => $unit->id,
							'question' => $question_id,
						)
					),
				)
			)
		);
		self::note();
		Card::close();
	}

	private static function texts_in_language( Unit $unit, string $uuid, array $versions ): array {
		$post = QuizScreens::post_in_language( $unit );
		if ( $post <= 0 || $post === (int) $unit->home_post_id ) {
			return array();
		}
		$out    = array();
		$frozen = array();
		foreach ( $versions as $v ) {
			if ( null === ( $v['frozen_at'] ?? null ) ) {
				$texts = Services::question_parser()->texts( $post )[ $uuid ] ?? null;
				if ( is_array( $texts ) ) {
					$out[ (int) $v['id'] ] = QuestionDisplay::texts_of_post( $texts );
				}
			} else {
				$frozen[] = (int) $v['id'];
			}
		}
		$lang = Services::unit_repo()->langs_for_posts( array( $post ) )[ $post ] ?? '';
		if ( array() !== $frozen && '' !== $lang ) {
			$out += Services::snapshots()->translated( $frozen, $lang );
		}
		return $out;
	}

	private static function with_texts( array $display, array $texts ): array {
		$own  = (string) ( $display['text'] ?? '' );
		$text = is_string( $texts['text'] ?? null ) ? $texts['text'] : '';
		if ( '' !== $text && QuestionDisplay::marker_set( $text ) === QuestionDisplay::marker_set( $own ) ) {
			$display['text'] = $text;
		}
		$labels = is_array( $texts['labels'] ?? null ) ? $texts['labels'] : array();
		foreach ( (array) ( $display['options'] ?? array() ) as $i => $option ) {
			$label = $labels[ (string) ( $option['uuid'] ?? '' ) ] ?? null;
			if ( is_string( $label ) && '' !== $label ) {
				$display['options'][ $i ]['label'] = $label;
			}
		}
		return $display;
	}

	public static function display_html( ?array $display, bool $exact, ?QuestionType $type ): string {
		if ( null === $display ) {
			return '<span class="rooster-lms-muted">' . esc_html__( 'No snapshot yet (the upgrade is still preparing it).', 'rooster-lms' ) . '</span>';
		}
		$html  = '<div class="rooster-lms-version-display">' . wp_kses_post( (string) ( $display['text'] ?? '' ) ) . '</div>';
		$sides = array( array(), array() );
		foreach ( (array) ( $display['options'] ?? array() ) as $option ) {
			$side             = 1 === (int) ( $option['side'] ?? 0 ) ? 1 : 0;
			$sides[ $side ][] = $exact ? wp_kses_post( (string) ( $option['label'] ?? '' ) ) : esc_html( (string) ( $option['label'] ?? '' ) );
		}
		if ( array() !== $sides[0] ) {
			$matching = QuestionType::MATCH === $type || QuestionType::LABEL === $type;
			$html    .= ( $matching ? '<p>' . esc_html__( 'Left side:', 'rooster-lms' ) . '</p>' : '' ) . '<ul class="rooster-lms-version-options"><li>' . implode( '</li><li>', $sides[0] ) . '</li></ul>';
		}
		if ( array() !== $sides[1] ) {
			$html .= '<p>' . esc_html__( 'Right side:', 'rooster-lms' ) . '</p><ul class="rooster-lms-version-targets"><li>' . implode( '</li><li>', $sides[1] ) . '</li></ul>';
		}
		$gaps = count( (array) ( $display['gaps'] ?? array() ) );
		if ( $gaps > 0 ) {
			$html .= '<p>' . esc_html(
				sprintf(
					/* translators: %s: number of gaps. */
					_n( '%s gap', '%s gaps', $gaps, 'rooster-lms' ),
					number_format_i18n( $gaps )
				)
			) . '</p>';
		}
		if ( ! $exact ) {
			$html .= '<p class="rooster-lms-muted rooster-lms-inexact">' . esc_html__( 'Recorded before version snapshots were kept: shown with today\'s wording, option labels without formatting and every option ever stored.', 'rooster-lms' ) . '</p>';
		}
		return $html;
	}

	public static function earlier( array $earlier ): string {
		$parts      = array();
		$n          = static fn( string $key ): int => (int) ( $earlier[ $key ] ?? 0 );
		$regradable = $n( 'regradable' );
		$partly     = $n( 'partly' );
		$kept       = $n( 'kept' );
		$awarded    = $n( 'awarded' );
		if ( $regradable > 0 ) {
			/* translators: %s: number of answers. */
			$parts[] = sprintf( _n( '%s answer can be regraded', '%s answers can be regraded', $regradable, 'rooster-lms' ), number_format_i18n( $regradable ) );
		}
		if ( $partly > 0 ) {
			/* translators: %s: number of answers. */
			$parts[] = sprintf( _n( '%s answer can partly be regraded', '%s answers can partly be regraded', $partly, 'rooster-lms' ), number_format_i18n( $partly ) );
		}
		if ( $kept > 0 ) {
			/* translators: %s: number of answers. */
			$parts[] = sprintf( _n( '%s keeps its grade', '%s keep their grades', $kept, 'rooster-lms' ), number_format_i18n( $kept ) );
		}
		if ( $awarded > 0 ) {
			/* translators: %s: number of answers. */
			$parts[] = sprintf( _n( '%s answer given full points', '%s answers given full points', $awarded, 'rooster-lms' ), number_format_i18n( $awarded ) );
		}
		return array() === $parts ? '—' : implode( '; ', $parts );
	}

	public static function needs_regrade( array $earlier ): bool {
		return (int) ( $earlier['regradable'] ?? 0 ) + (int) ( $earlier['partly'] ?? 0 ) > 0;
	}
}

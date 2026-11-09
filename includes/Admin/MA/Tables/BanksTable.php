<?php

namespace RoosterLMS\Admin\MA\Tables;

use RoosterLMS\Admin\MA\BanksPage;
use RoosterLMS\Admin\Tables\AdminTable;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\TablePage;
use RoosterLMS\UI\TableQuery;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class BanksTable extends AdminTable {

	public const ID = 'admin.question-banks';

	private const QUIZZES_SHOWN = 5;

	private array $draws = array();

	private array $quizzes = array();

	private array $types = array();

	private array $places = array();

	public function id(): string {
		return self::ID;
	}

	protected function slug(): string {
		return BanksPage::SLUG;
	}

	protected function page_args(): array {
		return array( 'tab' => 'banks' );
	}

	public function columns(): array {
		return array(
			new Column( 'bank', __( 'Question bank', 'rooster-lms' ), false, 'start', false ),
			new Column( 'state', __( 'Status', 'rooster-lms' ) ),
			new Column( 'questions', __( 'Questions', 'rooster-lms' ), false, 'end' ),
			new Column( 'types', __( 'Question types', 'rooster-lms' ) ),
			new Column( 'categories', __( 'Categories', 'rooster-lms' ) ),
			new Column( 'quizzes', __( 'Quizzes drawing from it', 'rooster-lms' ) ),
		);
	}

	public function paging(): string {
		return 'none';
	}

	public function mode(): string {
		return 'none';
	}

	public function search_label(): string {
		return __( 'Search banks', 'rooster-lms' );
	}

	public function caption(): string {
		return __( 'Question banks', 'rooster-lms' );
	}

	public function empty_text( bool $filtered ): string {
		return $filtered ? __( 'No bank matches this search.', 'rooster-lms' ) : __( 'No question banks yet. Make a quiz a bank in its settings (Questions: "Question bank"), outside any course; quizzes can then draw questions from it.', 'rooster-lms' );
	}

	public function table_class(): string {
		return 'rooster-lms-ma-banks';
	}

	public function can_view( int $user_id, array $context ): bool {
		return self::user_can( $user_id, BanksPage::CAP );
	}

	public function page( TableQuery $q ): TablePage {
		$banks = Services::banks()->banks( get_current_user_id() );
		if ( '' !== $q->search ) {
			$banks = array_values( array_filter( $banks, static fn( array $b ): bool => false !== mb_stripos( $b['title'], $q->search ) ) );
		}
		$this->draws   = array();
		$this->quizzes = array();
		$ids           = array_map( static fn( array $b ): int => $b['unit_id'], $banks );
		$this->types   = \RoosterLMS\Admin\Questions\QuestionRows::type_counts( $ids );
		if ( array() !== $ids ) {
			foreach ( Db::rows( 'SELECT DISTINCT bank_unit_id, quiz_unit_id FROM %i WHERE bank_unit_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') ORDER BY quiz_unit_id DESC', array_merge( array( Db::table( 'question_draws' ) ), $ids ) ) as $row ) {
				$this->draws[ (int) $row['bank_unit_id'] ][] = (int) $row['quiz_unit_id'];
			}
			$shown = array();
			foreach ( $this->draws as $quizzes ) {
				$shown = array_merge( $shown, array_slice( $quizzes, 0, self::QUIZZES_SHOWN ) );
			}
			$this->quizzes = array() === $shown ? array() : Services::posts()->titles( ObjectType::UNIT, array_values( array_unique( $shown ) ), Switcher::current() );
			$this->places = \RoosterLMS\Admin\Questions\QuestionRows::placements( $shown );
		}
		return new TablePage( $banks, count( $banks ) );
	}

	public function row( mixed $row ): string {
		if ( ! is_array( $row ) ) {
			return '';
		}
		$edit = $row['post_id'] > 0 ? (string) get_edit_post_link( (int) $row['post_id'], 'raw' ) : '';
		$name = '' !== $row['title'] ? $row['title'] : __( '(no title)', 'rooster-lms' );
		$questions = \RoosterLMS\Admin\Questions\QuestionRows::url( (int) $row['unit_id'] );
		$line      = \RoosterLMS\UI\Ui::kit_markup()
			? \RoosterLMS\Admin\RowActions::html( array( \RoosterLMS\Admin\RowActions::link( __( 'Edit the questions', 'rooster-lms' ), $questions ), \RoosterLMS\Admin\RowActions::link( __( 'Block editor', 'rooster-lms' ), $edit ) ) )
			: '<div class="row-actions rooster-lms-row-actions"><a href="' . esc_url( $questions ) . '">' . esc_html__( 'Edit the questions', 'rooster-lms' ) . '</a> | <a href="' . esc_url( $edit ) . '">' . esc_html__( 'Block editor', 'rooster-lms' ) . '</a></div>';
		$main      = '' !== $edit ? '<strong><a href="' . esc_url( $questions ) . '">' . esc_html( $name ) . '</a></strong>' . $line : '<strong>' . esc_html( $name ) . '</strong>';
		$cats = array();
		$all  = Services::question_categories()->all( true );
		arsort( $row['categories'] );
		foreach ( $row['categories'] as $cat => $n ) {
			$label  = 0 === (int) $cat ? __( 'No category', 'rooster-lms' ) : ( $all[ (int) $cat ]['name'] ?? '#' . (int) $cat );
			$cats[] = $label . ' (' . number_format_i18n( (int) $n ) . ')';
		}
		$quizzes = array();
		$list    = $this->draws[ (int) $row['unit_id'] ] ?? array();
		foreach ( array_slice( $list, 0, self::QUIZZES_SHOWN ) as $quiz ) {
			$entry     = $this->quizzes[ $quiz ] ?? null;
			$link      = null === $entry ? '' : (string) get_edit_post_link( (int) $entry['post_id'], 'raw' );
			$title     = null === $entry ? '#' . $quiz : $entry['title'];
			$places    = $this->places[ $quiz ] ?? array();
			$where     = array() !== $places ? ' <span class="rooster-lms-ma-muted" title="' . esc_attr( implode( '; ', array_map( array( \RoosterLMS\Admin\Questions\QuestionRows::class, 'place_path' ), $places ) ) ) . '">(' . \RoosterLMS\Admin\Questions\QuestionRows::place_links_html( $places[0] ) . ')</span>' : '';
			$quizzes[] = ( '' !== $link ? '<a href="' . esc_url( $link ) . '">' . esc_html( $title ) . '</a>' : esc_html( $title ) ) . $where;
		}
		$extra = count( $list ) - self::QUIZZES_SHOWN;
		if ( $extra > 0 ) {
			/* translators: %s: number of further quizzes. */
			$quizzes[] = esc_html( sprintf( _n( 'and %s other', 'and %s others', $extra, 'rooster-lms' ), number_format_i18n( $extra ) ) );
		}
		$state = match ( \RoosterLMS\Content\ObjectState::tryFrom( (int) $row['state'] ) ) {
			\RoosterLMS\Content\ObjectState::ACTIVE => Ui::badge( __( 'Active', 'rooster-lms' ), 'success' ),
			\RoosterLMS\Content\ObjectState::DRAFT => Ui::badge( __( 'Draft', 'rooster-lms' ), 'warning' ),
			default => Ui::badge( __( 'Archived', 'rooster-lms' ), 'secondary' ),
		};
		return '<tr data-bank="' . esc_attr( (string) (int) $row['unit_id'] ) . '"><td>' . $main . '</td>'
			. '<td>' . $state . '</td>'
			. '<td>' . esc_html( number_format_i18n( (int) $row['questions'] ) ) . '</td>'
			. '<td>' . \RoosterLMS\Admin\Questions\QuestionRows::types_html( $this->types[ (int) $row['unit_id'] ]['types'] ?? array() ) . '</td>'
			. '<td>' . esc_html( array() === $cats ? '—' : implode( ', ', $cats ) ) . '</td>'
			. '<td>' . ( array() === $quizzes ? '<span class="rooster-lms-ma-muted">' . esc_html__( 'None yet', 'rooster-lms' ) . '</span>' : implode( ', ', $quizzes ) ) . '</td></tr>';
	}
}

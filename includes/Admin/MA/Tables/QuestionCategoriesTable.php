<?php

namespace RoosterLMS\Admin\MA\Tables;

use RoosterLMS\Admin\Bulk;
use RoosterLMS\Admin\MA\BanksPage;
use RoosterLMS\Admin\MA\Screen;
use RoosterLMS\Admin\Tables\AdminTable;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Services;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\TablePage;
use RoosterLMS\UI\TableQuery;

defined( 'ABSPATH' ) || exit;

final class QuestionCategoriesTable extends AdminTable {

	public const ID = 'admin.question-categories';

	private array $counts = array();

	public function id(): string {
		return self::ID;
	}

	protected function slug(): string {
		return BanksPage::SLUG;
	}

	public function archived(): bool {
		return $this->ctx( 'archived' ) > 0;
	}

	protected function page_args(): array {
		return array( 'tab' => 'categories' ) + ( $this->archived() ? array( 'category_status' => 'archived' ) : array() );
	}

	public function columns(): array {
		return array(
			new Column( 'name', __( 'Name', 'rooster-lms' ), false, 'start', false ),
			new Column( 'slug', __( 'Slug', 'rooster-lms' ) ),
			new Column( 'questions', __( 'Questions', 'rooster-lms' ), false, 'end' ),
		);
	}

	public function paging(): string {
		return 'none';
	}

	public function mode(): string {
		return 'none';
	}

	public function search_label(): string {
		return __( 'Search categories', 'rooster-lms' );
	}

	public function bulk(): array {
		return Bulk::standard( $this->archived() ? 'archived' : 'active' );
	}

	public function bulk_fields(): array {
		return Bulk::fields( BanksPage::CATEGORIES_BULK );
	}

	public function caption(): string {
		return __( 'Question categories', 'rooster-lms' );
	}

	public function empty_text( bool $filtered ): string {
		if ( $filtered ) {
			return __( 'No category matches this search.', 'rooster-lms' );
		}
		return $this->archived() ? __( 'No archived categories.', 'rooster-lms' ) : __( 'No question categories yet. Add one, then give questions a category so quizzes can draw from it.', 'rooster-lms' );
	}

	public function table_class(): string {
		return 'rooster-lms-ma-qcats';
	}

	public function can_view( int $user_id, array $context ): bool {
		return self::user_can( $user_id, BanksPage::CAP );
	}

	public function page( TableQuery $q ): TablePage {
		$rows = array_values(
			array_filter(
				Services::question_categories()->all( true ),
				fn( array $c ): bool => ( $this->archived() ? 1 !== $c['state'] : 1 === $c['state'] ) && ( '' === $q->search || false !== mb_stripos( $c['name'], $q->search ) )
			)
		);
		$this->counts = array();
		if ( array() !== $rows ) {
			foreach ( Db::rows( 'SELECT category_id, COUNT(*) AS n FROM %i WHERE category_id IS NOT NULL AND state = 1 GROUP BY category_id', Db::table( 'questions' ) ) as $row ) {
				$this->counts[ (int) $row['category_id'] ] = (int) $row['n'];
			}
		}
		return new TablePage( $rows, count( $rows ) );
	}

	public function row( mixed $row ): string {
		if ( ! is_array( $row ) ) {
			return '';
		}
		$id      = (int) $row['id'];
		$path    = 'question-categories/' . $id;
		$used    = $this->counts[ $id ] ?? 0;
		$actions = array(
			1 === (int) $row['state'] ? Screen::call_button( __( 'Archive', 'rooster-lms' ), $path, 'PATCH', array( 'archived' => true ) ) : Screen::call_button( __( 'Restore', 'rooster-lms' ), $path, 'PATCH', array( 'archived' => false ) ),
			Screen::call_button( __( 'Delete', 'rooster-lms' ), $path, 'DELETE', array(), __( 'Delete this category? A category that questions still use is refused: archive it instead.', 'rooster-lms' ), 'is-destructive' ),
		);
		$name    = Screen::inline(
			$path,
			'name',
			(string) $row['name'],
			__( 'Name', 'rooster-lms' ),
			array(
				'max'   => 190,
				'class' => 'rooster-lms-ma-inline--wide',
			)
		);
		return '<tr data-category="' . esc_attr( (string) $id ) . '">' . DataTable::check_cell( $id, (string) $row['name'] )
			. '<td>' . str_replace( ' />', ' required />', $name ) . '<div class="row-actions rooster-lms-row-actions rooster-lms-ma-actions">' . implode( ' <span aria-hidden="true">|</span> ', $actions ) . '</div></td>'
			. '<td><code>' . esc_html( (string) $row['slug'] ) . '</code></td>'
			. '<td>' . esc_html( number_format_i18n( $used ) ) . '</td></tr>';
	}
}

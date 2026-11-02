<?php

namespace RoosterLMS\H5P\Admin;

use RoosterLMS\Admin\Bulk;
use RoosterLMS\Admin\RowActions;
use RoosterLMS\Admin\Tables\AdminTable;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\H5P\Engine;
use RoosterLMS\I18n\Format;
use RoosterLMS\I18n\Providers;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Filter;
use RoosterLMS\UI\TablePage;
use RoosterLMS\UI\TableQuery;

defined( 'ABSPATH' ) || exit;

final class ContentsTable extends AdminTable {

	public const ID = 'admin.h5p-contents';

	public function id(): string {
		return self::ID;
	}

	protected function slug(): string {
		return ContentsPage::SLUG;
	}

	public function view(): string {
		return ContentsPage::VIEWS[ $this->ctx( 'view' ) ] ?? 'all';
	}

	public function archived(): bool {
		return 'archived' === $this->view();
	}

	protected function page_args(): array {
		return $this->archived() ? array( 'view' => 'archived' ) : array();
	}

	public function columns(): array {
		return array(
			new Column( 'title', __( 'Content', 'rooster-lms' ), false, 'start', false ),
			new Column( 'type', __( 'Type', 'rooster-lms' ) ),
			new Column( 'language', __( 'Language', 'rooster-lms' ) ),
			new Column( 'used', __( 'Used in', 'rooster-lms' ) ),
			new Column( 'results', __( 'Results', 'rooster-lms' ), false, 'end' ),
			new Column( 'author', __( 'Author', 'rooster-lms' ) ),
			new Column( 'updated', __( 'Last edited', 'rooster-lms' ) ),
			new Column( 'id', __( 'ID', 'rooster-lms' ), false, 'end', true, false ),
		);
	}

	public function filters(): array {
		$types = array( '' => __( 'All types', 'rooster-lms' ) );
		foreach ( Engine::libraries( array( 'runnable' => true ) ) as $library ) {
			$types[ (string) $library['name'] ] = (string) $library['title'];
		}
		$filters   = array( new Filter( 'library', __( 'Type', 'rooster-lms' ), $types ) );
		$languages = Providers::current()->languages();
		if ( count( $languages ) > 1 ) {
			$options = array( '' => __( 'Any language', 'rooster-lms' ) );
			foreach ( $languages as $code ) {
				$options[ (string) $code ] = (string) $code;
			}
			$filters[] = new Filter( 'language', __( 'Language', 'rooster-lms' ), $options );
		}
		return $filters;
	}

	public function local_filters(): array {
		return array(
			'library'  => array(),
			'language' => array(),
		);
	}

	public function filter_values( mixed $row ): array {
		if ( ! is_array( $row ) ) {
			return array();
		}
		return array(
			'library'  => array( (string) ( $row['library']['name'] ?? '' ) ),
			'language' => array( (string) ( $row['language'] ?? '' ) ),
		);
	}

	public function search_label(): string {
		return __( 'Search interactive content', 'rooster-lms' );
	}

	public function default_order(): array {
		return array( 'updated', 'desc' );
	}

	public function kind(): string {
		return 'list';
	}

	public function caption(): string {
		return __( 'Interactive contents and where they are used', 'rooster-lms' );
	}

	public function empty_text( bool $filtered ): string {
		if ( $filtered ) {
			return __( 'No interactive content matches.', 'rooster-lms' );
		}
		return $this->archived() ? __( 'Nothing is archived.', 'rooster-lms' ) : __( 'No interactive content yet. Add one with “Add interactive content”, or upload a .h5p package below.', 'rooster-lms' );
	}

	public function table_class(): string {
		return 'rooster-lms-h5p-contents-table';
	}

	public function bulk(): array {
		return $this->archived()
			? array( Bulk::item( Bulk::RESTORE ), Bulk::delete_permanently() )
			: array( Bulk::item( Bulk::ARCHIVE ), Bulk::item( Bulk::DELETE ) );
	}

	public function bulk_fields(): array {
		return Bulk::fields( ContentsPage::BULK );
	}

	public function can_view( int $user_id, array $context ): bool {
		unset( $context );
		$type = get_post_type_object( PostTypes::LESSON );
		return null !== $type && self::user_can( $user_id, (string) $type->cap->edit_posts );
	}

	public function page( TableQuery $q ): TablePage {
		$filter = array( 'archived' => $this->archived() );
		if ( '' !== $q->search ) {
			$filter['search'] = $q->search;
		}
		$library = (string) $q->filter( 'library' );
		if ( '' !== $library ) {
			$filter['library'] = $library;
		}
		$language = (string) $q->filter( 'language' );
		if ( '' !== $language ) {
			$filter['language'] = $language;
		}
		$result = Engine::contents( $filter, $q->page, $q->per_page );
		return new TablePage( $result['rows'], (int) $result['total'] );
	}

	public function search_text( mixed $row ): string {
		if ( ! is_array( $row ) ) {
			return '';
		}
		return self::search_text_of( array( (string) $row['title'], (string) ( $row['library']['title'] ?? '' ) ) );
	}

	public function row( mixed $row ): string {
		if ( ! is_array( $row ) ) {
			return '';
		}
		$id    = (int) $row['id'];
		$title = '' !== trim( (string) $row['title'] ) ? (string) $row['title'] : __( '(no title)', 'rooster-lms' );
		$usage = (array) ( $row['usage'] ?? array() );
		$units = (int) ( $usage['units'] ?? 0 );
		$posts = (int) ( $usage['posts'] ?? 0 );
		$parts = array();
		if ( $units > 0 ) {
			/* translators: %s: number of H5P units. */
			$parts[] = sprintf( _n( '%s unit', '%s units', $units, 'rooster-lms' ), Format::number( $units ) );
		}
		if ( $posts > 0 ) {
			/* translators: %s: number of lessons holding the content's block. */
			$parts[] = sprintf( _n( '%s lesson', '%s lessons', $posts, 'rooster-lms' ), Format::number( $posts ) );
		}
		$used   = array() === $parts ? '<span class="rooster-lms-muted">' . esc_html__( 'Not used', 'rooster-lms' ) . '</span>' : esc_html( implode( ', ', $parts ) );
		$author = (string) ( $row['author']['name'] ?? '' );
		return sprintf(
			'<tr data-h5p-content="%1$d" data-rl-text="%10$s">%2$s<td><strong>%3$s</strong>%4$s</td><td>%5$s</td><td>%6$s</td><td>%7$s</td><td>%8$s</td><td>%9$s</td><td>%11$s</td><td>%1$d</td></tr>',
			$id,
			/* translators: %s: the title of an interactive content. */
			DataTable::check_cell( $id, sprintf( __( 'Select %s', 'rooster-lms' ), $title ) ),
			esc_html( $title ),
			RowActions::html( ContentsPage::row_actions( $row ) ),
			esc_html( (string) ( $row['library']['title'] ?? '' ) ) . ' <span class="rooster-lms-muted">' . esc_html( (string) ( $row['library']['version'] ?? '' ) ) . '</span>',
			esc_html( (string) $row['language'] ),
			$used,
			esc_html( Format::number( (int) ( $usage['results'] ?? 0 ) ) ),
			'' !== $author ? esc_html( $author ) : '<span class="rooster-lms-muted">' . esc_html__( 'Imported', 'rooster-lms' ) . '</span>',
			esc_attr( $this->search_text( $row ) ),
			esc_html( Format::datetime( (string) ( $row['updated_at'] ?? '' ) ) )
		);
	}
}

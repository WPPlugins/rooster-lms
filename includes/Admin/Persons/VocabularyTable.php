<?php

namespace RoosterLMS\Admin\Persons;

use RoosterLMS\Admin\Bulk;
use RoosterLMS\Admin\EditLanguage;
use RoosterLMS\Admin\NameFields;
use RoosterLMS\Admin\Tables\AdminTable;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Names;
use RoosterLMS\Persons\LinkState;
use RoosterLMS\Persons\PersonCaps;
use RoosterLMS\Persons\VocabItem;
use RoosterLMS\Persons\VocabState;
use RoosterLMS\Persons\Vocabulary;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\TablePage;
use RoosterLMS\UI\TableQuery;

defined( 'ABSPATH' ) || exit;

abstract class VocabularyTable extends AdminTable {

	private array $page = array();

	abstract public function vocabulary(): Vocabulary;

	protected function slug(): string {
		return PersonsPage::SLUG;
	}

	protected function page_args(): array {
		$args = array( 'tab' => PersonsPage::tab_of( $this->vocabulary() ) );
		if ( $this->archived() ) {
			$args[ VocabularyTab::VIEW_ARG ] = 'archived';
		}
		return $args;
	}

	public function archived(): bool {
		return $this->ctx( 'archived' ) > 0;
	}

	public function language(): string {
		return NameFields::multilingual() ? NameFields::language() : '';
	}

	public function columns(): array {
		return EditLanguage::with_column(
			array(
				new Column( 'name', __( 'Name', 'rooster-lms' ), false, 'start', false ),
				new Column( 'uses', __( 'Used by', 'rooster-lms' ) ),
			)
		);
	}

	public function paging(): string {
		return 'none';
	}

	public function bulk(): array {
		return Bulk::standard( $this->archived() ? 'archived' : 'active' );
	}

	public function bulk_fields(): array {
		return Bulk::fields( VocabularyTab::BULK ) + array( 'vocab' => $this->vocabulary()->route() );
	}

	public function caption(): string {
		return $this->vocabulary()->label();
	}

	public function empty_text( bool $filtered ): string {
		unset( $filtered );
		return $this->archived() ? __( 'Nothing is archived.', 'rooster-lms' ) : __( 'Nothing yet: add the first one above.', 'rooster-lms' );
	}

	public function table_class(): string {
		return 'rooster-lms-person-vocabulary';
	}

	public function can_view( int $user_id, array $context ): bool {
		return self::user_can( $user_id, PersonCaps::SITE_CAP );
	}

	public function page( TableQuery $q ): TablePage {
		unset( $q );
		$vocabulary = $this->vocabulary();
		$state      = $this->archived() ? VocabState::ARCHIVED : VocabState::ACTIVE;
		$items      = array_values( array_filter( Services::person_vocabularies()->all( $vocabulary, true ), static fn( VocabItem $i ): bool => $state === $i->state ) );
		$ids        = array_map( static fn( VocabItem $i ): int => $i->id, $items );
		$lang       = '' !== $this->language() ? $this->language() : Names::display_language();
		$stored     = array();
		foreach ( $items as $item ) {
			$stored[ $item->id ] = $item->name;
		}
		$this->page = array(
			'names' => array() === $ids ? array() : Services::person_vocabularies()->names( $vocabulary, $ids, $lang ),
			'uses'  => self::uses( $vocabulary, $ids ),
			'state' => EditLanguage::state( $vocabulary->text_object(), $stored ),
			'first' => $ids[0] ?? 0,
			'last'  => array() === $ids ? 0 : $ids[ count( $ids ) - 1 ],
		);
		return new TablePage( $items, count( $items ) );
	}

	public static function uses( Vocabulary $vocabulary, array $ids ): array {
		global $wpdb;
		if ( array() === $ids ) {
			return array();
		}
		$sql = match ( $vocabulary ) {
			Vocabulary::ROLE => SqlPart::of( 'SELECT role_id AS id, COUNT(*) AS n FROM %i WHERE state = %d', Db::table( 'person_links' ), LinkState::ACTIVE->value )->add( SqlPart::and_in( 'role_id', $ids ) )->add( ' GROUP BY role_id' ),
			Vocabulary::TAG => SqlPart::of( 'SELECT tag_id AS id, COUNT(*) AS n FROM %i WHERE 1 = 1', Db::table( 'person_tag_map' ) )->add( SqlPart::and_in( 'tag_id', $ids ) )->add( ' GROUP BY tag_id' ),
			Vocabulary::GROUP_TYPE => SqlPart::of( 'SELECT type_id AS id, COUNT(*) AS n FROM %i WHERE 1 = 1', Db::table( 'person_groups' ) )->add( SqlPart::and_in( 'type_id', $ids ) )->add( ' GROUP BY type_id' ),
		};
		$out = array();
		foreach ( Db::rows( $sql ) as $row ) {
			$out[ (int) $row['id'] ] = (int) $row['n'];
		}
		return $out;
	}

	private function uses_text( int $count ): string {
		if ( 0 === $count ) {
			return __( 'Not used', 'rooster-lms' );
		}
		return match ( $this->vocabulary() ) {
			/* translators: %s: number of links. */
			Vocabulary::ROLE => sprintf( _n( '%s membership or link', '%s memberships and links', $count, 'rooster-lms' ), number_format_i18n( $count ) ),
			/* translators: %s: number of persons. */
			Vocabulary::TAG => sprintf( _nx( '%s person', '%s persons', $count, 'persons', 'rooster-lms' ), number_format_i18n( $count ) ),
			/* translators: %s: number of committees. */
			Vocabulary::GROUP_TYPE => sprintf( _n( '%s committee', '%s committees', $count, 'rooster-lms' ), number_format_i18n( $count ) ),
		};
	}

	public function row( mixed $row ): string {
		if ( ! $row instanceof VocabItem ) {
			return '';
		}
		$name = (string) ( $this->page['names'][ $row->id ] ?? $row->name );
		$edit = VocabularyTab::edit_url( $this->vocabulary(), $row->id );
		$uses = (int) ( $this->page['uses'][ $row->id ] ?? 0 );
		return sprintf(
			'<tr data-vocab-item="%1$d">%2$s<td><strong><a class="row-title" href="%3$s">%4$s</a></strong><br /><span class="rooster-lms-muted" dir="ltr">%5$s</span>%6$s</td>%7$s<td>%8$s</td></tr>',
			(int) $row->id,
			/* translators: %s: an item's name. */
			DataTable::check_cell( $row->id, sprintf( __( 'Select %s', 'rooster-lms' ), $name ) ),
			esc_url( EditLanguage::link( $edit ) ),
			esc_html( $name ),
			esc_html( $row->slug ),
			\RoosterLMS\Admin\RowActions::html( VocabularyTab::row_actions( $this->vocabulary(), $row, $name, $row->id === $this->page['first'], $row->id === $this->page['last'] ) ),
			EditLanguage::cell( $this->page['state'], $row->id, $edit ),
			esc_html( $this->uses_text( $uses ) )
		);
	}
}
